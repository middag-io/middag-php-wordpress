<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http;

use LogicException;
use Middag\Framework\Exception\ErrorCode;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessOutcome;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\AccessSource;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\Contract\ResponseEmitterInterface;
use Middag\WordPress\Http\Routing\RestRouteAttributeRegistrar;
use Middag\WordPress\Http\Routing\RestRouteRegistrar;
use Middag\WordPress\Support\HookSupport;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use stdClass;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;
use Throwable;
use WeakMap;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The REST entry of a product (WP-007 rules 7 to 10, WP-008 rules 16 to 19).
 *
 * - **One registration path.** {@see registerRoute()} is the only code that
 *   calls `register_rest_route()`. Both registrars
 *   ({@see RestRouteRegistrar}, {@see RestRouteAttributeRegistrar}) call it;
 *   a controller never supplies a permission callback.
 * - **The permission callback is the gate.** {@see authorize()} converts the
 *   request once, reads the action's requirements with the framework reader
 *   and calls `AccessGate::decide()`. It has no side effect beyond logging, so
 *   WordPress may call it again, also to build the `Allow` header, and
 *   `OPTIONS` is decided like any other method.
 * - **The kernel decides again.** {@see handle()} hands the same converted
 *   request to the product's framework kernel (`http_kernel`), whose access
 *   listener calls the same gate; arguments come from the framework's
 *   argument resolver, never from `get_param()`.
 *
 * @api
 */
final class WpRestKernel
{
    /** The key of a registered endpoint that names this kernel's action. */
    public const string HANDLER_KEY = '_middaglib_rest_action';

    /** The challenge of a 401, the one the kernel's access listener sends. */
    public const string CHALLENGE = 'Session';

    /** @var WeakMap<WP_REST_Request, Request> each REST request converted once */
    private WeakMap $converted;

    /** @var WeakMap<WP_REST_Response, Response> responses whose body WordPress cannot carry */
    private WeakMap $kept;

    /** The identity of this kernel on the endpoints it registered. */
    private readonly stdClass $token;

    private bool $hooked = false;

    private bool $mainHandled = false;

    private int $depth = 0;

    public function __construct(
        private readonly HttpKernelInterface $kernel,
        private readonly AccessGate $gate,
        private readonly AccessRequirementReader $reader,
        private readonly WpRequestFactory $requests,
        private readonly ?CapabilityCheckerInterface $capabilities = null,
        private readonly ?WpAuthenticator $authenticator = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ResponseEmitterInterface $emitter = new PhpSapiEmitter(),
    ) {
        $this->converted = new WeakMap();
        $this->kept = new WeakMap();
        $this->token = new stdClass();
    }

    /**
     * Register one REST route: the gate as its permission callback and the
     * kernel as its callback. A route without methods takes every method
     * (`WP_REST_Server::ALLMETHODS`).
     *
     * The action is a public instance method that is neither the constructor
     * nor a magic method other than `__invoke()`, and a route that requires
     * login declares a capability (WP-008, rule 4): the registration holds the
     * rule whatever the compile pass read.
     *
     * @param list<string> $methods
     *
     * @throws LogicException when the action does not exist or is not a public instance method, its access cannot be read, it requires login and declares no capability, or it declares login or a capability whose port is not bound; nothing is registered then
     */
    public function registerRoute(string $apiNamespace, string $path, array $methods, string $controllerClass, string $action): void
    {
        $route = sprintf('"%s%s" (%s::%s())', $apiNamespace, $path, $controllerClass, $action);

        if (!method_exists($controllerClass, $action)) {
            throw new LogicException(sprintf('The REST route %s names an action that does not exist.', $route));
        }

        $method = new ReflectionMethod($controllerClass, $action);
        $name = $method->getName();

        if (!$method->isPublic() || $method->isStatic() || $method->isConstructor() || ($name !== '__invoke' && str_starts_with($name, '__'))) {
            throw new LogicException(sprintf('The REST route %s names a method that is not an action; an action is a public instance method, neither the constructor nor a magic method other than __invoke().', $route));
        }

        $requirements = $this->reader->forAction($controllerClass, $action);

        if ($requirements->login && !$this->gate->hasAuthenticator()) {
            throw new LogicException(sprintf('The REST route %s declares #[Auth], which requires login, but no authenticator is bound; it is not registered.', $route));
        }

        if ($requirements->source !== AccessSource::OptOut && $requirements->requirements === []) {
            throw new LogicException(sprintf('The REST route %s requires login and declares no capability; on WordPress any visitor can be a logged-in user. Declare #[Auth(capabilities: [...])] with a key of the capability map, or #[Auth(login: false)] for a public route; it is not registered.', $route));
        }

        if ($requirements->requirements !== [] && !$this->capabilities instanceof CapabilityCheckerInterface) {
            throw new LogicException(sprintf('The REST route %s declares a capability, but no capability checker is bound; it is not registered.', $route));
        }

        $this->hook();

        register_rest_route($apiNamespace, $path, [
            'methods' => $methods === [] ? WP_REST_Server::ALLMETHODS : array_values(array_unique(array_map(strtoupper(...), $methods))),
            'callback' => fn (WP_REST_Request $request): WP_REST_Response => $this->handle($controllerClass, $action, $request),
            'permission_callback' => fn (WP_REST_Request $request): bool|WP_Error => $this->authorize($controllerClass, $action, $request),
            self::HANDLER_KEY => [$this->token, $controllerClass, $action],
        ]);
    }

    /**
     * The permission callback: the gate's decision on the converted request.
     *
     * | Outcome | Result |
     * |---|---|
     * | `Granted` | `true` |
     * | `LoginRequired` | `WP_Error('unauthorized', ..., ['status' => 401, 'error' => 'unauthorized'])` |
     * | `CapabilityDenied` | `WP_Error('forbidden', ..., ['status' => 403, 'error' => 'forbidden'])` |
     * | `CsrfRejected` | `WP_Error('csrf_token_mismatch', ..., ['status' => 403, 'error' => 'csrf_token_mismatch'])` |
     *
     * It never throws: a `Throwable` while converting, reading or deciding is
     * logged at `critical` and answers `forbidden`.
     */
    public function authorize(string $controllerClass, string $action, WP_REST_Request $request): true|WP_Error
    {
        try {
            $this->authenticator?->assertKnownHostState();
            $outcome = $this->gate->decide($this->reader->forAction($controllerClass, $action), $this->convert($request));
        } catch (Throwable $throwable) {
            $this->log('The REST permission check failed; the request is refused.', $throwable, $controllerClass, $action);

            return $this->error(Response::HTTP_FORBIDDEN);
        }

        return match ($outcome) {
            AccessOutcome::Granted => true,
            AccessOutcome::LoginRequired => $this->error(Response::HTTP_UNAUTHORIZED),
            AccessOutcome::CapabilityDenied => $this->error(Response::HTTP_FORBIDDEN),
            AccessOutcome::CsrfRejected => $this->error(Response::HTTP_FORBIDDEN, ErrorCode::CSRF_TOKEN_MISMATCH),
        };
    }

    /**
     * The route callback: the product's framework kernel handles the
     * converted request, as the main request for the first route of the
     * process and as a sub-request for any other, and its response goes back
     * to WordPress.
     */
    public function handle(string $controllerClass, string $action, WP_REST_Request $request): WP_REST_Response
    {
        $type = !$this->mainHandled && $this->depth === 0 ? HttpKernelInterface::MAIN_REQUEST : HttpKernelInterface::SUB_REQUEST;

        try {
            $converted = $this->convert($request);
            $converted->attributes->set('_controller', [$controllerClass, $action]);

            ++$this->depth;

            try {
                $response = $this->kernel->handle($converted, $type);
            } finally {
                --$this->depth;
            }
        } catch (Throwable $throwable) {
            $this->log('The REST route failed outside the kernel; the request answers 500.', $throwable, $controllerClass, $action);

            return $this->errorResponse(Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        if ($type === HttpKernelInterface::MAIN_REQUEST) {
            $this->mainHandled = true;
            $this->terminateOnShutdown($converted, $response);
        }

        return $this->toRestResponse($response);
    }

    /**
     * `rest_post_dispatch`: a 401 of this kernel's route carries the
     * `WWW-Authenticate` challenge.
     *
     * @internal hooked by the kernel
     */
    public function challenge(mixed $response): mixed
    {
        if ($response instanceof WP_REST_Response && $response->get_status() === Response::HTTP_UNAUTHORIZED && $this->ownsHandler($response->get_matched_handler())
            && !isset($response->get_headers()['WWW-Authenticate'])) {
            $response->header('WWW-Authenticate', self::CHALLENGE);
        }

        return $response;
    }

    /**
     * `rest_pre_serve_request`: a response WordPress cannot echo as JSON (a
     * file, a stream, a body that is not JSON, cookies) is sent by the
     * framework's response object; WordPress has already sent its status and
     * headers.
     *
     * @internal hooked by the kernel
     */
    public function serve(mixed $served, mixed $result = null): mixed
    {
        if ($served === true || !$result instanceof WP_REST_Response || !isset($this->kept[$result])) {
            return $served;
        }

        $response = $this->kept[$result];

        foreach ($response->headers->getCookies() as $cookie) {
            $this->emitter->header('Set-Cookie', (string) $cookie);
        }

        $response->sendContent();

        return true;
    }

    /**
     * The `WP_Error` of a refusal: the code is `ErrorCode::resolve()`'s, so it
     * equals the envelope the kernel renders (WP-007, rule 10).
     */
    private function error(int $status, ?string $declared = null): WP_Error
    {
        $code = ErrorCode::resolve($status, $declared);

        return new WP_Error($code, Response::$statusTexts[$status] ?? 'Error', ['status' => $status, 'error' => $code]);
    }

    private function errorResponse(int $status): WP_REST_Response
    {
        $code = ErrorCode::resolve($status);

        return new WP_REST_Response(['error' => $code, 'message' => Response::$statusTexts[$status] ?? 'Error'], $status);
    }

    private function hook(): void
    {
        if ($this->hooked) {
            return;
        }

        $this->hooked = true;

        if ($this->authenticator instanceof WpAuthenticator) {
            HookSupport::addFilter('rest_authentication_errors', $this->authenticator->recordAuthenticationResult(...), 100);
        }

        HookSupport::addFilter('rest_post_dispatch', $this->challenge(...), 10, 1);
        HookSupport::addFilter('rest_pre_serve_request', $this->serve(...), 11, 2);
    }

    /**
     * Each REST request is converted once: the permission callback, a second
     * permission call for the `Allow` header and the route callback decide on
     * the same object.
     */
    private function convert(WP_REST_Request $request): Request
    {
        if (!isset($this->converted[$request])) {
            $converted = $this->requests->fromRestRequest($request);
            // A REST client always gets the JSON answer, never a login redirect.
            $converted->attributes->set('_format', 'json');
            $this->converted[$request] = $converted;
        }

        return $this->converted[$request];
    }

    private function toRestResponse(Response $response): WP_REST_Response
    {
        $headers = [];

        foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            $headers[$name] = implode(', ', array_map(strval(...), $values));
        }

        $status = $response->getStatusCode();
        $type = strtolower((string) $response->headers->get('Content-Type', ''));

        if ($response->headers->getCookies() === [] && (str_starts_with($type, 'application/json') || str_ends_with(explode(';', $type)[0], '+json'))) {
            $content = $response->getContent();

            if (\is_string($content)) {
                try {
                    return new WP_REST_Response($content === '' ? null : json_decode($content, true, 512, JSON_THROW_ON_ERROR), $status, $headers);
                } catch (Throwable) {
                    // Not JSON after all: send the body as it is.
                }
            }
        }

        $rest = new WP_REST_Response(null, $status, $headers);
        $this->kept[$rest] = $response;

        return $rest;
    }

    private function terminateOnShutdown(Request $request, Response $response): void
    {
        if (!$this->kernel instanceof TerminableInterface) {
            return;
        }

        $kernel = $this->kernel;
        HookSupport::addAction('shutdown', static function () use ($kernel, $request, $response): void {
            $kernel->terminate($request, $response);
        });
    }

    /**
     * Whether a matched endpoint is one this kernel registered.
     */
    private function ownsHandler(mixed $handler): bool
    {
        return \is_array($handler) && \is_array($handler[self::HANDLER_KEY] ?? null) && ($handler[self::HANDLER_KEY][0] ?? null) === $this->token;
    }

    private function log(string $message, Throwable $throwable, string $controllerClass, string $action): void
    {
        try {
            $this->logger?->critical($message, ['exception' => $throwable, 'controller' => $controllerClass, 'action' => $action]);
        } catch (Throwable) {
            // The request is already refused; a broken logger must not turn the refusal into a 500.
        }
    }
}
