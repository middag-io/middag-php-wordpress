<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Security;

use InvalidArgumentException;
use LogicException;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessOutcome;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\AccessRequirements;
use Middag\Framework\Http\Security\AccessSource;
use Middag\Framework\Http\Security\SafeRequest;
use Middag\WordPress\Exception\WordPressAdapterException;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\RefusedForm;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * The gate of a WordPress callback that does not enter through the kernel
 * (WP-008, rules 24 and 25): an `admin_post_*` or `wp_ajax_*` handler, a
 * menu or Settings page callback, a shortcode, a block render, a filter
 * that returns domain data. The callback names a domain action, the method
 * that carries `#[Auth]` (and `#[Csrf]`), and runs its body only when the
 * kernel's own gate grants it, on the request the factory builds from the
 * physical request.
 *
 * - {@see decide()} answers the outcome. A request whose real method is
 *   not in the callback's list is refused before the gate
 *   (`CsrfRejected`): WordPress fires these callbacks for any method.
 * - {@see enforce()} serves a callback with no empty value: it ends the
 *   request with `wp_die()` and 401, 403 or 405 (500 for an unknown host
 *   state), and then with `exit` when the site's `wp_die()` handler
 *   returns; it returns only on a grant.
 * - {@see isGranted()} serves a callback that only returns a value and
 *   changes nothing: it decides login and capability, runs no CSRF step,
 *   and answers false on any refusal or failure, so the callback returns its
 *   empty value (`''` for a shortcode, its input for a filter).
 *
 * Login is never enough: an action that is not public and declares no
 * capability is a `LogicException` at every call. CSRF does not apply to a
 * safe method; a callback that acts on a GET action link passes
 * `nonceOnSafeMethod: true`, and the link carries the `_wpnonce` of
 * `<componentName>:<tokenId>` ({@see WpNonceVerifier::actionUrl()}). A
 * method list with a safe method (`GET`, `HEAD`, `OPTIONS`, `TRACE`, `QUERY`) for an
 * action that is not `#[Csrf(disabled: true)]` must say which it is:
 * without `nonceOnSafeMethod` it is a `LogicException`, so a state-changing
 * handler that lists GET is never reachable from an image tag on another
 * site by omission; a page that only renders passes `false`.
 *
 * @api
 */
final readonly class WpCallbackGate
{
    /** The methods CSRF does not apply to, as the framework's SafeRequest lists them. */
    private const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'QUERY'];

    public function __construct(
        private AccessGate $gate,
        private AccessRequirementReader $reader,
        private WpRequestFactory $requests,
        private WpNonceVerifier $nonces,
        private LoggerInterface $logger,
        private ?WpAuthenticator $authenticator = null,
    ) {}

    /**
     * @param list<string> $methods           the HTTP methods the callback accepts
     * @param null|bool    $nonceOnSafeMethod whether a safe method needs the action link's nonce; required when the list holds a safe method and the action checks CSRF
     *
     * @throws InvalidArgumentException  for an empty method list or the REST surface
     * @throws LogicException            when the action requires login and declares no capability, its access cannot be read, or the list holds a safe method of an action that checks CSRF and `nonceOnSafeMethod` is not given
     * @throws WordPressAdapterException for an unknown host state (WP-008, rule 7): no outcome stands for it, so the caller fails closed
     */
    public function decide(object|string $controller, string $action, WpSurface $surface, array $methods, ?bool $nonceOnSafeMethod = null): AccessOutcome
    {
        [$requirements, $request, $nonceOnSafeMethod] = $this->prepare($controller, $action, $surface, $methods, $nonceOnSafeMethod);

        if (!$this->accepts($request, $methods)) {
            return AccessOutcome::CsrfRejected;
        }

        return $this->outcome($requirements, $request, $nonceOnSafeMethod);
    }

    /**
     * Return on a grant; otherwise end the request through `wp_die()`: 405
     * for a method outside the list, 401 for a caller who is not logged in,
     * 413 for a form that PHP refused for its size, 403 for the rest, 500 for an
     * unknown host state.
     *
     * @param list<string> $methods           the HTTP methods the callback accepts
     * @param null|bool    $nonceOnSafeMethod whether a safe method needs the action link's nonce; required when the list holds a safe method and the action checks CSRF
     *
     * @throws InvalidArgumentException for an empty method list or the REST surface
     * @throws LogicException           when the action requires login and declares no capability, its access cannot be read, or the list holds a safe method of an action that checks CSRF and `nonceOnSafeMethod` is not given
     */
    public function enforce(object|string $controller, string $action, WpSurface $surface, array $methods, ?bool $nonceOnSafeMethod = null): void
    {
        [$requirements, $request, $nonceOnSafeMethod] = $this->prepare($controller, $action, $surface, $methods, $nonceOnSafeMethod);

        if (!$this->accepts($request, $methods)) {
            if (!headers_sent()) {
                header('Allow: ' . implode(', ', $this->normalized($methods)));
            }

            $this->refuse('Method not allowed.', 405);
        }

        try {
            $outcome = $this->outcome($requirements, $request, $nonceOnSafeMethod);
        } catch (Throwable $throwable) {
            $this->logger->critical('The access of a WordPress callback could not be decided; the request answers 500.', ['exception' => $throwable, 'action' => $this->describe($controller, $action)]);

            $this->refuse('The request could not be completed.', 500);
        }

        match ($outcome) {
            AccessOutcome::Granted => null,
            AccessOutcome::LoginRequired => $this->refuse('Authentication required.', 401),
            AccessOutcome::CapabilityDenied => $this->refuse('Access denied.', 403),
            AccessOutcome::CsrfRejected => RefusedForm::of($request) instanceof HttpException
                ? $this->refuse('The form is larger than the server accepts.', 413)
                : $this->refuse('The link you followed has expired.', 403),
        };
    }

    /**
     * Whether login and capability grant the action, with no CSRF step:
     * false on any refusal or failure (logged).
     *
     * @throws InvalidArgumentException for the REST surface
     * @throws LogicException           when the action requires login and declares no capability, or its access cannot be read
     */
    public function isGranted(object|string $controller, string $action, WpSurface $surface): bool
    {
        $requirements = $this->requirements($controller, $action);
        $this->assertSurface($surface);

        try {
            $this->authenticator?->assertKnownHostState();

            return $this->gate->decide($requirements->withCsrf(true, $requirements->csrfTokenId), $this->requests->fromGlobals($surface)) === AccessOutcome::Granted;
        } catch (Throwable $throwable) {
            $this->logger->critical('The access of a WordPress callback could not be decided; it is refused.', ['exception' => $throwable, 'action' => $this->describe($controller, $action)]);

            return false;
        }
    }

    /**
     * The requirements, the request and the link nonce choice of a call that
     * takes a method list.
     *
     * @param list<string> $methods
     *
     * @return array{0: AccessRequirements, 1: Request, 2: bool}
     */
    private function prepare(object|string $controller, string $action, WpSurface $surface, array $methods, ?bool $nonceOnSafeMethod): array
    {
        $requirements = $this->requirements($controller, $action);
        $this->assertSurface($surface);

        if ($methods === []) {
            throw new InvalidArgumentException(sprintf('The callback of %s lists no method; list the methods it accepts (["POST"] when it changes state).', $this->describe($controller, $action)));
        }

        if ($nonceOnSafeMethod === null && !$requirements->csrfExempt && array_intersect($this->normalized($methods), self::SAFE_METHODS) !== []) {
            throw new LogicException(sprintf('The callback of %s accepts a safe method and its action checks CSRF; pass nonceOnSafeMethod: true for an action link built with WpNonceVerifier::actionUrl(), or false for a callback that only renders.', $this->describe($controller, $action)));
        }

        return [$requirements, $this->requests->fromGlobals($surface), $nonceOnSafeMethod ?? false];
    }

    /**
     * The action's declaration; login alone is refused (WP-008, rule 4).
     */
    private function requirements(object|string $controller, string $action): AccessRequirements
    {
        $requirements = $this->reader->forAction($controller, $action);

        if ($requirements->source !== AccessSource::OptOut && $requirements->requirements === []) {
            throw new LogicException(sprintf('The callback action %s requires login and declares no capability; on WordPress any visitor can be a logged-in user. Declare #[Auth(capabilities: [...])] with a key of the capability map, or #[Auth(login: false)].', $this->describe($controller, $action)));
        }

        return $requirements;
    }

    /**
     * The gate's outcome, then the action link's nonce on a safe method when
     * the callback asks for it.
     */
    private function outcome(AccessRequirements $requirements, Request $request, bool $nonceOnSafeMethod): AccessOutcome
    {
        $this->authenticator?->assertKnownHostState();

        $outcome = $this->gate->decide($requirements, $request);

        if ($outcome !== AccessOutcome::Granted || !$nonceOnSafeMethod || $requirements->csrfExempt || !SafeRequest::check($request)) {
            return $outcome;
        }

        return $this->nonces->isActionLinkValid($request, $requirements->csrfTokenId) ? AccessOutcome::Granted : AccessOutcome::CsrfRejected;
    }

    /**
     * Whether the real method of the request is one the callback accepts: an
     * override never turns a GET into an accepted POST.
     *
     * @param list<string> $methods
     */
    private function accepts(Request $request, array $methods): bool
    {
        return \in_array($request->getRealMethod(), $this->normalized($methods), true);
    }

    /**
     * @param list<string> $methods
     *
     * @return list<string>
     */
    private function normalized(array $methods): array
    {
        return array_values(array_unique(array_map(strtoupper(...), $methods)));
    }

    /**
     * End the request with `wp_die()` and the status. WordPress leaves the
     * end to the `wp_die()` handler, which another plugin may replace with
     * one that returns; the refused callback must not run its body then, so
     * the request ends here whatever the handler did.
     */
    private function refuse(string $message, int $status): never
    {
        wp_die($message, '', ['response' => $status]);

        // @phpstan-ignore deadCode.unreachable (the stubs declare wp_die() never; WordPress returns when the handler does)
        exit;
    }

    private function assertSurface(WpSurface $surface): void
    {
        if ($surface === WpSurface::Rest) {
            throw new InvalidArgumentException('A REST route is decided by its permission callback and the kernel, never by the callback gate.');
        }
    }

    private function describe(object|string $controller, string $action): string
    {
        return (\is_object($controller) ? $controller::class : $controller) . '::' . $action . '()';
    }
}
