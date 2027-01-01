<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Auth;

use ArrayObject;
use Closure;
use InvalidArgumentException;
use LogicException;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Security\TargetPath;
use Middag\WordPress\Exception\WordPressAdapterException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Throwable;
use WeakMap;
use WP_Error;
use WP_Session_Tokens;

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
 * bearer token for which the plugin's `bearerTokenCheck` names the current
 * user) and that carries no login cookie. The verdict is a fact of the physical request, computed once,
 * and answered only for a `Request` the request factory built with
 * `fromGlobals()` or `fromRestRequest()` and registered with {@see adopt()}.
 *
 * The outcome WordPress recorded for the request (the application-password
 * status and the `rest_authentication_errors` result) is read against a
 * closed list of host error codes: a listed code is "not authenticated", any
 * other code is an unknown host state and {@see check()} throws.
 *
 * @api
 */
final readonly class WpAuthenticator implements AuthenticatorInterface
{
    /**
     * The host error codes that mean "not authenticated" (WP-008, rule 7).
     *
     * @var list<string>
     */
    public const array NOT_AUTHENTICATED_CODES = [
        'rest_cookie_invalid_nonce',
        'incorrect_password',
        'invalid_username',
        'invalid_email',
        'application_passwords_disabled',
        'application_passwords_disabled_for_user',
    ];

    /** @var WeakMap<Request, true> the requests the factory built from the physical request */
    private WeakMap $adopted;

    /** @var ArrayObject<string, mixed> the verdict of the physical request and the authentication result WordPress recorded */
    private ArrayObject $verdict;

    /**
     * @param null|Closure(): ?int $bearerTokenCheck the plugin's answer to "which user did the token of this request authenticate";
     *                                               the container passes a closure over `WpBearerTokenCheck`, which reads
     *                                               `WpPluginOptions::$bearerTokenCheck` at run time
     */
    public function __construct(
        private LoggerInterface $logger,
        private ?Closure $bearerTokenCheck = null,
        private ?RequestStack $requests = null,
    ) {
        $this->adopted = new WeakMap();

        /** @var ArrayObject<string, mixed> $verdict */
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

    /**
     * Ends every login of the person, on every device: WordPress accepts none
     * of their session tokens from the next request on, and the plugin's
     * session of each one goes with it. `$keepCurrent` keeps the login that
     * asks, only when the person is the one of this request.
     *
     * An application password is not a session and stays: WordPress revokes it
     * on the profile of the user.
     *
     * @throws InvalidArgumentException when the id is not one of a WordPress user, a positive integer
     */
    public function endAllSessions(int|string $userId, bool $keepCurrent = false): void
    {
        $id = \is_int($userId) ? $userId : (preg_match('/^[1-9][0-9]*$/D', $userId) === 1 ? (int) $userId : 0);

        if ($id <= 0) {
            throw new InvalidArgumentException('The id of a WordPress user is a positive integer.');
        }

        $sessions = WP_Session_Tokens::get_instance($id);
        $token = $keepCurrent && $id === get_current_user_id() ? wp_get_session_token() : '';

        if ($token === '') {
            $sessions->destroy_all();

            return;
        }

        $sessions->destroy_others($token);
    }

    /**
     * @throws WordPressAdapterException when WordPress recorded an authentication error outside the closed list
     */
    public function check(): bool
    {
        if (!$this->assertKnownHostState()) {
            return false;
        }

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

    /**
     * Record the result of `rest_authentication_errors`, returned unchanged.
     * The REST kernel hooks it at priority 100, after the cookie and
     * application-password checks of core.
     *
     * @internal called through the `rest_authentication_errors` filter only
     */
    public function recordAuthenticationResult(mixed $result): mixed
    {
        $this->verdict['authentication'] = $result;

        return $result;
    }

    /**
     * Whether the host state is one the authenticator knows: false for an
     * error code of the closed list (not authenticated), true for no error.
     *
     * @internal read by the REST kernel before it asks the gate
     *
     * @throws WordPressAdapterException for any other error code
     */
    public function assertKnownHostState(): bool
    {
        global $wp_rest_application_password_status;

        foreach ([$this->verdict['authentication'] ?? null, $wp_rest_application_password_status ?? null] as $outcome) {
            if (!$outcome instanceof WP_Error) {
                continue;
            }

            $code = $outcome->get_error_code();

            if (!\in_array($code, self::NOT_AUTHENTICATED_CODES, true)) {
                throw new WordPressAdapterException(sprintf('WordPress recorded the authentication error "%s", which is not one the adapter knows; the request is refused.', $code));
            }

            return false;
        }

        return true;
    }

    /**
     * The login page of WordPress, which brings the user back to the page of
     * the request. The page is the path and query the browser asked for, with
     * no host, and only when it can be opened again: a read, never the target
     * of a form.
     */
    public function loginPath(): string
    {
        $request = $this->requests?->getMainRequest();

        return wp_login_url($request instanceof Request ? TargetPath::targetOf($request) ?? '' : '');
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

        // WordPress turns the method of a REST request into the one that
        // `?_method=` or `X-HTTP-Method-Override` names, whatever the physical
        // method (class-wp-rest-server.php:390-393). A link of another site
        // makes the browser send a GET with no `Origin`, and with the Basic
        // credentials it keeps for the site; overridden to DELETE it would be
        // a write no origin check sees. A physical safe method with an
        // override is never stateless, so such a write needs the nonce.
        $physical = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        if (\in_array($physical, ['GET', 'HEAD', 'OPTIONS', 'TRACE'], true) && (isset($_GET['_method']) || isset($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']))) {
            return false;
        }

        if (rest_get_authenticated_app_password() !== null) {
            return true;
        }

        $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';

        if (!$this->bearerTokenCheck instanceof Closure || !\is_string($authorization) || stripos($authorization, 'Bearer ') !== 0) {
            return false;
        }

        // The check names the user the token authenticated. Only when that is
        // the current user did the token set it: another determine_current_user
        // filter (an SSO cookie that is not a WordPress login cookie) may have
        // picked another user, and a cross-origin page can send both, so the
        // request is then not stateless and its write needs the nonce.
        try {
            $tokenUser = ($this->bearerTokenCheck)();

            return \is_int($tokenUser) && $tokenUser > 0 && $tokenUser === get_current_user_id();
        } catch (Throwable $throwable) {
            $this->logger->error('The bearer token check failed; the request is not stateless: {message}', ['message' => $throwable->getMessage()]);

            return false;
        }
    }
}
