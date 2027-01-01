<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http;

use LogicException;
use Middag\Framework\Exception\ErrorCode;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Response\ErrorEnvelope;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessOutcome;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\AccessSource;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\Framework\Observability\RequestId;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\Emission\PhpSapi;
use Middag\WordPress\Http\Emission\SapiInterface;
use Middag\WordPress\Http\Routing\RestRouteAttributeRegistrar;
use Middag\WordPress\Http\Routing\RestRouteRegistrar;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Support\HookSupport;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use stdClass;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;
use Throwable;
use WeakMap;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The REST entry of a plugin (WP-007 rules 7 to 10, WP-008 rules 16 to 19).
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
 *   request to the plugin's framework kernel (`http_kernel`), whose access
 *   listener calls the same gate; arguments come from the framework's
 *   argument resolver, never from `get_param()`.
 * - **CORS only with `#[Cors]`.** {@see preflight()} answers the CORS
 *   preflight of a route of this kernel before WordPress's `OPTIONS` handler
 *   and before the gate, and {@see cors()} replaces the headers WordPress
 *   core sends on every REST response of this kernel, a `?_envelope` one
 *   included, with the ones of the route's `#[Cors]` ({@see WpRestCors}); a
 *   route without it, a path of this kernel no endpoint answered, and the
 *   index WordPress serves for a namespace of this kernel get none.
 *
 * @api
 */
final class WpRestKernel
{
    /** The key of a registered endpoint that names this kernel's action. */
    public const string HANDLER_KEY = '_middaglib_rest_action';

    /**
     * The route args key that carries the `#[Route]` defaults of the route, so
     * a default declared only on the attribute reaches the action as a request
     * attribute. WordPress has no notion of a route default: it passes the URL
     * captures and nothing else.
     */
    public const string DEFAULTS_KEY = '_middaglib_rest_defaults';

    /** The challenge of a 401, the one the kernel's access listener sends. */
    public const string CHALLENGE = 'Session';

    /** @var WeakMap<WP_REST_Request, Request> each REST request converted once */
    private WeakMap $converted;

    /** @var WeakMap<WP_REST_Response, Response> responses whose body WordPress cannot carry */
    private WeakMap $kept;

    /** @var WeakMap<WP_REST_Response, true> the preflight answers of this kernel */
    private WeakMap $preflights;

    /** @var WeakMap<WP_REST_Request, WP_REST_Response> the dispatched response of each served request, before any envelope */
    private WeakMap $dispatched;

    private readonly SapiInterface $sapi;

    private readonly WpResponseEmitter $emitter;

    /** @var array<string, true> the namespaces this kernel registered routes in, lower case */
    private array $namespaces = [];

    /**
     * @var list<array{namespace: string, path: string, methods: list<string>, controller: class-string, action: string}> each route registered, for the route access report
     */
    private array $registered = [];

    /** The identity of this kernel on the endpoints it registered. */
    private readonly stdClass $token;

    private bool $hooked = false;

    /**
     * The outermost REST request: the first one the REST server dispatches
     * in a request WordPress serves as REST whose route and method are the
     * ones WordPress serves. A batch item, a nested `rest_do_request()`
     * (before the outer dispatch too) and a dispatch from a page are never it.
     */
    private ?WP_REST_Request $outermost = null;

    /** Whether the first dispatch of the process was seen. */
    private bool $dispatchSeen = false;

    /**
     * @param null|SapiInterface                 $sapi      @internal test seam: the header side of the SAPI for the CORS headers; PHP's own by default; a plugin leaves it at its default
     * @param null|HostComponentContextInterface $component the plugin the kernel serves for (WP-011, "Serving plugin"); the container passes it. Code that builds the kernel with `new` passes it by name (`component: $context`), after the test seam, so the positions before it can change without breaking the call
     */
    public function __construct(
        private readonly HttpKernelInterface $kernel,
        private readonly AccessGate $gate,
        private readonly AccessRequirementReader $reader,
        private readonly WpRequestFactory $requests,
        private readonly LoggerInterface $logger,
        private readonly ?CapabilityCheckerInterface $capabilities = null,
        private readonly ?WpAuthenticator $authenticator = null,
        ?WpResponseEmitter $emitter = null,
        ?SapiInterface $sapi = null,
        private readonly ?HostComponentContextInterface $component = null,
    ) {
        $this->sapi = $sapi ?? new PhpSapi();
        $this->emitter = $emitter ?? new WpResponseEmitter($logger, false, $this->sapi);
        $this->converted = new WeakMap();
        $this->kept = new WeakMap();
        $this->preflights = new WeakMap();
        $this->dispatched = new WeakMap();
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
     * @param class-string $controllerClass
     *
     * @throws LogicException when the action does not exist or is not a public instance method, its access cannot be read, it requires login and declares no capability, or it declares login or a capability whose port is not bound; nothing is registered then
     */
    public function registerRoute(string $apiNamespace, string $path, array $methods, string $controllerClass, string $action, array $defaults = []): void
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
        $this->namespaces[strtolower(trim($apiNamespace, '/'))] = true;

        register_rest_route($apiNamespace, $path, [
            'methods' => $methods === [] ? WP_REST_Server::ALLMETHODS : array_values(array_unique(array_map(strtoupper(...), $methods))),
            'callback' => fn (WP_REST_Request $request): WP_REST_Response => $this->handle($controllerClass, $action, $request),
            'permission_callback' => fn (WP_REST_Request $request): bool|WP_Error => $this->authorize($controllerClass, $action, $request),
            self::HANDLER_KEY => [$this->token, $controllerClass, $action],
            self::DEFAULTS_KEY => $defaults,
        ]);

        $this->registered[] = ['namespace' => $apiNamespace, 'path' => $path, 'methods' => $methods, 'controller' => $controllerClass, 'action' => $action];
    }

    /**
     * Every route {@see registerRoute()} registered in this request, the
     * registrars' and a plugin's direct calls alike, as it was given.
     *
     * @internal read by the route access report
     *
     * @return list<array{namespace: string, path: string, methods: list<string>, controller: class-string, action: string}>
     */
    public function registeredRoutes(): array
    {
        return $this->registered;
    }

    /**
     * The permission callback: the gate's decision on the converted request.
     *
     * | Outcome | Result |
     * |---|---|
     * | `Granted` | `true` |
     * | `LoginRequired` | `WP_Error('unauthorized', ..., ['status' => 401, 'error' => 'unauthorized'])` |
     * | `CapabilityDenied` | `WP_Error('forbidden', ..., ['status' => 403, 'error' => 'forbidden'])` |
     * | `CsrfRejected` | `WP_Error('csrf_token_mismatch', ..., ['status' => 403, 'error' => 'csrf_token_mismatch'])`, or a 413 when PHP refused the form for its size |
     *
     * It never throws: a `Throwable` while converting, reading or deciding is
     * logged at `critical` and answers `forbidden`.
     */
    public function authorize(string $controllerClass, string $action, WP_REST_Request $request): true|WP_Error
    {
        try {
            $this->authenticator?->assertKnownHostState();
            $converted = $this->convert($request);
            $outcome = $this->gate->decide($this->reader->forAction($controllerClass, $action), $converted);
        } catch (Throwable $throwable) {
            $this->log('The REST permission check failed; the request is refused.', $throwable, $controllerClass, $action);

            return $this->error(Response::HTTP_FORBIDDEN);
        }

        return match ($outcome) {
            AccessOutcome::Granted => true,
            AccessOutcome::LoginRequired => $this->error(Response::HTTP_UNAUTHORIZED),
            AccessOutcome::CapabilityDenied => $this->error(Response::HTTP_FORBIDDEN),
            AccessOutcome::CsrfRejected => RefusedForm::of($converted) instanceof HttpException
                ? $this->error(Response::HTTP_REQUEST_ENTITY_TOO_LARGE)
                : $this->error(Response::HTTP_FORBIDDEN, ErrorCode::CSRF_TOKEN_MISMATCH),
        };
    }

    /**
     * The route callback: the plugin's framework kernel handles the
     * converted request, as the main request for the first route of the
     * process and as a sub-request for any other, and its response goes back
     * to WordPress.
     */
    public function handle(string $controllerClass, string $action, WP_REST_Request $request): WP_REST_Response
    {
        // Only the outermost route of the serving plugin is a main request;
        // a batch item, a nested rest_do_request() and a second handling are
        // sub-requests (WP-011, "Serving plugin").
        $type = $request === $this->outermost && WpKernel::claimMainRequest($this->componentKey())
            ? HttpKernelInterface::MAIN_REQUEST
            : HttpKernelInterface::SUB_REQUEST;

        try {
            $converted = $this->convert($request);
            $converted->attributes->set('_controller', [$controllerClass, $action]);

            $response = $this->kernel->handle($converted, $type);
        } catch (Throwable $throwable) {
            $this->log('The REST route failed outside the kernel; the request answers 500.', $throwable, $controllerClass, $action);

            return $this->errorResponse(Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        if ($type === HttpKernelInterface::MAIN_REQUEST) {
            $this->terminateOnShutdown($converted, $response);
        }

        return $this->toRestResponse($response);
    }

    /**
     * `rest_pre_dispatch`, first of all: the first dispatch of a request
     * WordPress serves as REST whose route and method are the served ones
     * ({@see WpRequestFactory::servedRestRoute()}) is the outermost one. A
     * `rest_do_request()` made before it (on `rest_api_init`,
     * `rest_authentication_errors` or a CORS filter) has another route or
     * method: it is not, and the outermost is still to come. Any dispatch
     * after the outermost (a batch item, a nested `rest_do_request()`) is
     * not, and neither is a first dispatch outside a REST request (a page
     * calling `rest_do_request()`).
     *
     * @internal hooked by the kernel
     */
    public function recordOutermost(mixed $result, mixed $server = null, mixed $request = null): mixed
    {
        if (!$this->dispatchSeen && $request instanceof WP_REST_Request && wp_is_serving_rest_request()) {
            $served = WpRequestFactory::servedRestRoute();

            if ($served === null || $request->get_route() !== $served['route'] || $request->get_method() !== $served['method']) {
                return $result;
            }

            $this->outermost = $request;
        }

        $this->dispatchSeen = true;

        return $result;
    }

    /**
     * `rest_pre_dispatch`, last: no path of this kernel answers `?_jsonp=`.
     * WordPress wraps the answer in a function of the caller's choice, which a
     * page of any other site loads with `<script>`, past the `#[Cors]` of the
     * route. The action does not run. The `rest_jsonp_enabled` filter of
     * WordPress would refuse it for every plugin of the site.
     *
     * @internal hooked by the kernel
     */
    public function refuseJsonp(mixed $result, mixed $server = null, mixed $request = null): mixed
    {
        if (!$server instanceof WP_REST_Server || !$request instanceof WP_REST_Request) {
            return $result;
        }

        // A nested dispatch, such as `?_embed`, goes in the answer of the outermost request.
        $callback = $request->get_query_params()['_jsonp'] ?? $this->outermost?->get_query_params()['_jsonp'] ?? null;

        return $callback === null || !$this->ownsPath($server, $request->get_route()) ? $result : $this->error(Response::HTTP_BAD_REQUEST);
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
     * `rest_post_dispatch`: an error on a path of this kernel says the id of
     * the request in the header and has the envelope of the kernel as its body, also when WordPress wrote it:
     * a refusal of the permission callback, of the arguments or of the
     * authentication, and a `404` in one of its namespaces.
     *
     * @internal hooked by the kernel
     */
    public function identify(mixed $response, mixed $server = null, mixed $request = null): mixed
    {
        if (!$response instanceof WP_REST_Response || $response->get_status() < Response::HTTP_BAD_REQUEST
            || !$server instanceof WP_REST_Server || !$request instanceof WP_REST_Request || !$this->ownsPath($server, $request->get_route())) {
            return $response;
        }

        $id = $response->get_headers()[RequestId::HEADER] ?? null;

        if ($id === null) {
            $id = WpRequestId::current();
            $response->header(RequestId::HEADER, $id);
        }

        $body = $response->get_data();

        // The shape of a `WP_Error`; the envelope of the kernel has the id already.
        // It becomes that envelope, so every error of the plugin has one form.
        if (\is_array($body) && isset($body['code']) && !isset($body['error']) && (!isset($body['data']) || \is_array($body['data']))) {
            $declared = \is_string($body['data']['error'] ?? null) ? $body['data']['error'] : null;
            $code = ErrorCode::resolve($response->get_status(), $declared);
            $message = \is_string($body['message'] ?? null) ? $body['message'] : Response::$statusTexts[$response->get_status()] ?? 'Error';
            $envelope = ErrorEnvelope::body($code, $message) + ['request' => $body['data']['request'] ?? $id];

            // In an error that WordPress wrote, its `code` and `data` stay beside the
            // envelope: its scripts read them, and `wp.apiFetch` renews an expired
            // nonce by the code.
            if ($declared === null) {
                $body['data']['request'] ??= $id;
                $envelope += $body;
            }

            $response->set_data($envelope);
        }

        return $response;
    }

    /**
     * `rest_post_dispatch`, last: the response the request was dispatched
     * to, kept so {@see cors()} decides on it even when WordPress wraps it in
     * a new response for `?_envelope`.
     *
     * @internal hooked by the kernel
     */
    public function dispatched(mixed $response, mixed $server = null, mixed $request = null): mixed
    {
        if ($response instanceof WP_REST_Response && $request instanceof WP_REST_Request) {
            $this->dispatched[$request] = $response;
        }

        return $response;
    }

    /**
     * `rest_pre_dispatch`, before WordPress's `OPTIONS` handler: the CORS
     * preflight of a route of this kernel (an `OPTIONS` with `Origin` and
     * `Access-Control-Request-Method`) answers 204 with the headers of the
     * `#[Cors]` of the action the requested method reaches, and none without
     * it. The gate does not decide it and no action runs for it, and its body
     * never lists the route. WordPress's own authentication check runs before
     * this filter, and WordPress calls the permission callback, which has no
     * side effect, for the `Allow` header of the answer. A preflight of another plugin's route,
     * or an `OPTIONS` that is no preflight, is left to WordPress.
     *
     * @internal hooked by the kernel
     */
    public function preflight(mixed $result, mixed $server = null, mixed $request = null): mixed
    {
        if ($result !== null || !$server instanceof WP_REST_Server || !$request instanceof WP_REST_Request || strtoupper($request->get_method()) !== 'OPTIONS') {
            return $result;
        }

        $origin = (string) $request->get_header('origin');
        $requested = strtoupper(trim((string) $request->get_header('access_control_request_method')));

        if ($origin === '' || preg_match('/^[!#$%&\'*+.^_`|~0-9A-Z-]+$/', $requested) !== 1) {
            return $result;
        }

        $matched = $this->ownRoute($server, $request->get_route());

        if ($matched === null) {
            return $result;
        }

        [$route, $endpoints] = $matched;
        $cors = null;

        foreach ($endpoints as $endpoint) {
            if (\is_array($endpoint) && \is_array($endpoint['methods'] ?? null) && isset($endpoint['methods'][$requested])) {
                if (!$this->ownsHandler($endpoint)) {
                    return $result;
                }

                $cors = WpRestCors::policy($endpoint[self::HANDLER_KEY][1], $endpoint[self::HANDLER_KEY][2]);

                break;
            }
        }

        $response = new WP_REST_Response(null, Response::HTTP_NO_CONTENT, WpRestCors::preflight($cors, $origin, $requested));
        $response->set_matched_route($route);
        $this->preflights[$response] = true;

        return $response;
    }

    /**
     * `rest_pre_serve_request`, after WordPress core's
     * `rest_send_cors_headers()`: on a response of this kernel every
     * `Access-Control-*` header sent so far is removed, and only the headers
     * of the route's `#[Cors]` are sent: the preflight's, the ones the
     * framework kernel's CORS listener set, or, for a refusal of the
     * permission callback, the policy's own. A response no endpoint answered
     * on a path of this kernel (an `OPTIONS` that is no preflight, a refusal
     * of WordPress's authentication before dispatch, a `404` in one of its
     * namespaces) and the index WordPress serves for one of its namespaces
     * get none. Another plugin's response is left as WordPress
     * sends it. The decision reads the response the request was
     * dispatched to, so a `?_envelope` wrapper, which carries no matched
     * handler, gets the same headers as the response it wraps.
     *
     * @internal hooked by the kernel
     */
    public function cors(mixed $served, mixed $result = null, mixed $request = null, mixed $server = null): mixed
    {
        if (!$result instanceof WP_REST_Response || !$request instanceof WP_REST_Request) {
            return $served;
        }

        $result = $this->dispatched[$request] ?? $result;

        $names = array_map(strtolower(...), WpRestCors::HEADERS);
        $own = [];

        foreach ($result->get_headers() as $name => $value) {
            if (\is_string($name) && \in_array(strtolower($name), $names, true) && \is_scalar($value)) {
                $own[$name] = (string) $value;
            }
        }

        $handler = $result->get_matched_handler();

        if (isset($this->preflights[$result])) {
            $headers = $own;
        } elseif ($this->ownsHandler($handler)) {
            /** @var array{0: stdClass, 1: string, 2: string} $action */
            $action = $handler[self::HANDLER_KEY];
            $headers = isset(array_change_key_case($own)['access-control-allow-origin'])
                ? $own
                : WpRestCors::actual(WpRestCors::policy($action[1], $action[2]), $request->get_header('origin'));
        } elseif ($this->isNamespaceIndex($result->get_matched_route(), [$handler])) {
            $headers = [];
        } elseif ($handler === null && $server instanceof WP_REST_Server && $this->ownsPath($server, $request->get_route())) {
            $headers = [];
        } else {
            return $served;
        }

        foreach (WpRestCors::HEADERS as $name) {
            $this->sapi->remove($name);
        }

        foreach ($headers as $name => $value) {
            $this->sapi->header($name . ': ' . $value, true, $result->get_status());
        }

        return $served;
    }

    /**
     * `rest_pre_serve_request`: a response WordPress cannot echo as JSON (a
     * file, a stream, a body that is not JSON, cookies) is sent by the
     * {@see WpResponseEmitter}, whose status line and header replace policy
     * put the response's own status, headers and cookies over the ones
     * WordPress queued; WordPress echoes nothing and the body streams
     * (WP-007, rule 9).
     *
     * @internal hooked by the kernel
     */
    public function serve(mixed $served, mixed $result = null): mixed
    {
        if ($served === true || !$result instanceof WP_REST_Response || !isset($this->kept[$result])) {
            return $served;
        }

        $response = $this->kept[$result];

        // The status and part of the body may be out: log, never rethrow, and
        // tell WordPress it was served (WP-007, rule 13). The kernel's
        // terminate stays armed on shutdown.
        try {
            $this->emitter->emit($response);
        } catch (Throwable $throwable) {
            $this->logger->error('The REST response could not be emitted: {exception}', ['exception' => $throwable]);
        }

        return true;
    }

    /**
     * Write the `#[Route]` defaults of the matched route as request
     * attributes, under the captures: an attribute already set, which is a URL
     * capture or one of the adapter's own, always wins, as a capture wins over
     * a default in Symfony.
     *
     * @internal the merge rule, exposed so it can be read and tested on its own
     *
     * @param array<array-key, mixed> $defaults
     */
    public static function applyRouteDefaults(Request $request, array $defaults): void
    {
        // Read once: the captures as they are, before any default is written,
        // so one default can never shadow another's test. `array_key_exists`
        // and not `->has()`: WP-011 keeps `has()` out of src/.
        $captured = $request->attributes->all();

        foreach ($defaults as $name => $value) {
            if (!\array_key_exists((string) $name, $captured)) {
                $request->attributes->set((string) $name, $value);
            }
        }
    }

    /**
     * The `WP_Error` of a refusal: the code is `ErrorCode::resolve()`'s, so it
     * equals the envelope the kernel renders (WP-007, rule 10). The kernel did
     * not run, so the id of the request goes in the data, and {@see identify()}
     * gives the answer the form of that envelope.
     */
    private function error(int $status, ?string $declared = null): WP_Error
    {
        $code = ErrorCode::resolve($status, $declared);

        return new WP_Error($code, Response::$statusTexts[$status] ?? 'Error', ['status' => $status, 'error' => $code, 'request' => WpRequestId::current()]);
    }

    /**
     * The decoded JSON body as `WP_REST_Response` data: objects become arrays,
     * so `_fields`, `_embed` and `rest_post_dispatch` read them as WordPress's
     * own data, except an empty object, which stays an object so WordPress
     * encodes it back as `{}`, never `[]`.
     */
    private static function restData(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);

            return $properties === [] ? $value : array_map(self::restData(...), $properties);
        }

        return \is_array($value) ? array_map(self::restData(...), $value) : $value;
    }

    private function errorResponse(int $status): WP_REST_Response
    {
        $code = ErrorCode::resolve($status);

        // The client-safe text the renderer writes for a server error.
        $message = $status === Response::HTTP_INTERNAL_SERVER_ERROR ? 'Server Error' : Response::$statusTexts[$status] ?? 'Server Error';

        $request = WpRequestId::current();

        return new WP_REST_Response(ErrorEnvelope::body($code, $message) + ['request' => $request], $status, ['Cache-Control' => 'no-store', RequestId::HEADER => $request]);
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

        HookSupport::addFilter('rest_pre_dispatch', $this->recordOutermost(...), PHP_INT_MIN, 3);
        HookSupport::addFilter('rest_pre_dispatch', $this->preflight(...), 9, 3);
        HookSupport::addFilter('rest_pre_dispatch', $this->refuseJsonp(...), PHP_INT_MAX, 3);
        HookSupport::addFilter('rest_post_dispatch', $this->challenge(...), 10, 1);
        HookSupport::addFilter('rest_post_dispatch', $this->identify(...), 10, 3);
        HookSupport::addFilter('rest_post_dispatch', $this->dispatched(...), PHP_INT_MAX, 3);
        HookSupport::addFilter('rest_pre_serve_request', $this->cors(...), 11, 4);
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

            // The `#[Route]` defaults of the matched route; WordPress itself
            // carries only the captures.
            $defaults = $request->get_attributes()[self::DEFAULTS_KEY] ?? [];
            self::applyRouteDefaults($converted, \is_array($defaults) ? $defaults : []);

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
                    return new WP_REST_Response($content === '' ? null : self::restData(json_decode($content, false, 512, JSON_THROW_ON_ERROR)), $status, $headers);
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
     * The route a REST path matches, matched as WordPress's `OPTIONS` handler
     * does, when one of its endpoints is this kernel's.
     *
     * @return null|array{0: string, 1: array<mixed>}
     */
    private function ownRoute(WP_REST_Server $server, string $path): ?array
    {
        foreach ($server->get_routes() as $route => $endpoints) {
            if (!\is_string($route) || preg_match('@^' . $route . '$@i', $path) !== 1) {
                continue;
            }

            foreach ((array) $endpoints as $endpoint) {
                if ($this->ownsHandler($endpoint)) {
                    return [$route, (array) $endpoints];
                }
            }

            return null;
        }

        return null;
    }

    /**
     * Whether a REST path is this kernel's: the route it matches has an
     * endpoint of this kernel, or it matches no route and lies in a namespace
     * this kernel registered routes in, or it is the index of such a namespace.
     */
    private function ownsPath(WP_REST_Server $server, string $path): bool
    {
        foreach ($server->get_routes() as $route => $endpoints) {
            if (\is_string($route) && preg_match('@^' . $route . '$@i', $path) === 1) {
                foreach ((array) $endpoints as $endpoint) {
                    if ($this->ownsHandler($endpoint)) {
                        return true;
                    }
                }

                return $this->isNamespaceIndex($route, (array) $endpoints);
            }
        }

        $path = strtolower(trim($path, '/')) . '/';

        foreach (array_keys($this->namespaces) as $namespace) {
            if (str_starts_with($path, $namespace . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a route is the index WordPress adds for a namespace this kernel
     * registered routes in (`/<namespace>`, answered by
     * `WP_REST_Server::get_namespace_index()`): it lists the kernel's routes
     * and is a path of the kernel, so it carries no CORS header of core.
     *
     * @param array<mixed> $endpoints
     */
    private function isNamespaceIndex(string $route, array $endpoints): bool
    {
        if ($endpoints === [] || !isset($this->namespaces[strtolower(trim($route, '/'))])) {
            return false;
        }

        foreach ($endpoints as $endpoint) {
            $callback = \is_array($endpoint) ? ($endpoint['callback'] ?? null) : null;

            if (!\is_array($callback) || !($callback[0] ?? null) instanceof WP_REST_Server || ($callback[1] ?? null) !== 'get_namespace_index') {
                return false;
            }
        }

        return true;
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
            $this->logger->critical($message, ['exception' => $throwable, 'controller' => $controllerClass, 'action' => $action]);
        } catch (Throwable) {
            // The request is already refused; a broken logger must not turn the refusal into a 500.
        }
    }

    /**
     * The key the serving plugin is recorded under: the component, or this
     * kernel when it was built without one.
     */
    private function componentKey(): string
    {
        return $this->component?->componentName() ?? 'rest-kernel-' . spl_object_id($this);
    }
}
