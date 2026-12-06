<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Auth;

use ArrayObject;
use Closure;
use LogicException;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Throwable;
use WeakMap;

/**
 * The framework's authenticator port on WordPress (WP-008, rule 7).
 *
 * It reads the user WordPress resolved for the request (cookie, application
 * password or a token plugin through `determine_current_user`) and never sets
 * one. `check()` is true only for a real logged-in user, and on multisite only
 * for a member of the current site or a network super admin. WordPress owns
 * the session, so `login()` and `logout()` throw.
 *
 * Only this class says which request is stateless: a REST request on which
 * WordPress validated a non-cookie credential (an application password, or a
 * bearer token the product's `bearerTokenCheck` confirms) and that carries no
 * login cookie. The verdict is a fact of the physical request, computed once,
 * and answered only for a `Request` the request factory built and registered
 * with {@see adopt()}.
 *
 * @api
 */
final readonly class WpAuthenticator implements AuthenticatorInterface
{
    /** @var WeakMap<Request, true> the requests the factory built from the physical request */
    private WeakMap $adopted;

    /** @var ArrayObject<string, bool> the verdict of the physical request, computed at the first question */
    private ArrayObject $verdict;

    /**
     * @param null|Closure(): bool $bearerTokenCheck the product's answer to "a token plugin authenticated this request";
     *                                               the container passes a closure over `WpBearerTokenCheck`, which reads
     *                                               `WpProductOptions::$bearerTokenCheck` at run time
     */
    public function __construct(
        private ?Closure $bearerTokenCheck = null,
        private ?LoggerInterface $logger = null,
    ) {
        $this->adopted = new WeakMap();

        /** @var ArrayObject<string, bool> $verdict */
        $verdict = new ArrayObject();
        $this->verdict = $verdict;
    }

    /**
     * @param array<string, mixed> $attributes
     *
     * @throws LogicException always: WordPress owns the session (`wp-login.php`)
     */
    public function login(int|string $userId, array $attributes = []): void
    {
        throw new LogicException('WordPress owns the login: the user signs in through wp-login.php, never through the adapter.');
    }

    /**
     * @throws LogicException always: WordPress owns the session (`wp_logout()`)
     */
    public function logout(): void
    {
        throw new LogicException('WordPress owns the logout: call wp_logout(), never the adapter.');
    }

    public function check(): bool
    {
        if (!is_user_logged_in()) {
            return false;
        }

        $id = get_current_user_id();

        if ($id <= 0) {
            return false;
        }

        return !(is_multisite() && !is_super_admin($id) && !is_user_member_of_blog($id));
    }

    public function id(): ?int
    {
        return $this->check() ? get_current_user_id() : null;
    }

    /**
     * @return null|array{id: int, login: string, display_name: string, email: string, roles: list<string>}
     */
    public function user(): ?array
    {
        if (!$this->check()) {
            return null;
        }

        $user = wp_get_current_user();

        return [
            'id' => $user->ID,
            'login' => $user->user_login,
            'display_name' => $user->display_name,
            'email' => $user->user_email,
            'roles' => array_values(array_map('strval', $user->roles)),
        ];
    }

    public function loginPath(): string
    {
        return wp_login_url();
    }

    /**
     * Register a request the factory built from the physical request.
     *
     * @internal called by the request factory only
     */
    public function adopt(Request $request): void
    {
        $this->adopted[$request] = true;
    }

    /**
     * Whether `$request` is the physical request and WordPress authenticated
     * it with a non-cookie credential. False for any request the factory did
     * not adopt.
     *
     * @internal read by the nonce verifier
     */
    public function isStateless(Request $request): bool
    {
        if (!isset($this->adopted[$request])) {
            return false;
        }

        if (!$this->verdict->offsetExists('stateless')) {
            $this->verdict['stateless'] = $this->computeStateless();
        }

        return $this->verdict['stateless'] === true;
    }

    private function computeStateless(): bool
    {
        if (!wp_is_serving_rest_request() || !$this->check()) {
            return false;
        }

        foreach (['AUTH_COOKIE', 'SECURE_AUTH_COOKIE', 'LOGGED_IN_COOKIE'] as $constant) {
            if (\defined($constant) && isset($_COOKIE[(string) \constant($constant)])) {
                return false;
            }
        }

        if (rest_get_authenticated_app_password() !== null) {
            return true;
        }

        $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';

        if (!$this->bearerTokenCheck instanceof Closure || !\is_string($authorization) || stripos($authorization, 'Bearer ') !== 0) {
            return false;
        }

        try {
            return ($this->bearerTokenCheck)() === true;
        } catch (Throwable $throwable) {
            $this->logger?->error('The bearer token check failed; the request is not stateless: {message}', ['message' => $throwable->getMessage()]);

            return false;
        }
    }
}
