<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Admin;

use LogicException;
use Middag\Framework\Exception\ErrorCode;
use Middag\Framework\Exception\MiddagAuthenticationException;
use Middag\Framework\Exception\MiddagAuthorizationException;
use Middag\Framework\Exception\MiddagCsrfTokenMismatchException;
use Middag\Framework\Exception\MiddagException;
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\Request\ExpectsJson;
use Middag\Framework\Http\Routing\RedirectingUrlMatcher;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessOutcome;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\AccessRequirements;
use Middag\Framework\Http\Security\AccessSource;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\WordPress\Http\Contract\ResponseEmitterInterface;
use Middag\WordPress\Http\Contract\RouterInterface;
use Middag\WordPress\Http\PhpSapiEmitter;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Security\WpCapabilityMap;
use Middag\WordPress\Support\AdminSupport;
use Middag\WordPress\Support\HookSupport;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\RequestMatcherInterface;
use Symfony\Component\Routing\Matcher\UrlMatcherInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Throwable;

/**
 * The admin entry of a product (WP-007, WP-008 rule 23, WP-011).
 *
 * The library registers it, with the product's kernel (`http_kernel`) and the
 * kernel's access gate, and the product kernel's `handle()` calls
 * {@see handleEarlyRequest()} on `admin_init`. Three steps:
 *
 * - **`register()` on `admin_menu`** adds the menu tree. Each page carries a
 *   domain capability key: the mapped WordPress capability goes to the menu,
 *   so WordPress hides the entry from users without it. An unmapped key is a
 *   `LogicException`; there is no default capability.
 * - **`handleEarlyRequest()` on `admin_init`** acts only on `admin.php` with a
 *   `page` this product registered; in `admin-post.php`, `admin-ajax.php` or
 *   any other script it does nothing. It builds the request once through
 *   {@see WpRequestFactory}, re-targeted at the synthetic route path (the
 *   `route` query value, or the page's route base), matches it once with the
 *   kernel's own URL matcher (`middag.url_matcher`, over the router's
 *   collection) and asks the kernel's access gate once, for the page's
 *   requirement joined with the action's own `#[Auth]` and `#[Csrf]`. A
 *   refusal is rendered by the framework renderer. A granted route is written
 *   into the request's attributes and handed to the kernel as the main
 *   request, so the kernel's `RouterListener` does not match again and the
 *   kernel runs exactly the route the gate decided. A safe request that
 *   matches no route runs the product's {@see AdminPageFallbackInterface};
 *   without one, or for an unsafe method, the entry answers 404 (405 for a
 *   method the page's route does not take). Before the gate is asked, the
 *   path is bound to the page: a path, or a route (the routes behind a 405
 *   and a route whose condition fails included), that belongs to another
 *   page answers 404 without the gate, the kernel or the fallback, alike
 *   whether a route exists there or not ({@see belongsTo()}). A trailing-slash
 *   or scheme redirect of the matcher answers the same 404.
 * - **Emission.** A 200 HTML render of a safe, non-Inertia request is split:
 *   status, headers and cookies leave on `admin_init`, before WordPress prints
 *   the admin header, and {@see renderApp()}, the menu page callback, emits the
 *   body inside the shell and calls no kernel. Any other response (a redirect,
 *   a download, an error, a response to an unsafe method or to an Inertia XHR)
 *   is emitted on `admin_init`, the kernel terminates, and the request ends
 *   through the emitter.
 *
 * The registrar holds no capability or nonce code of its own: the decision is
 * the gate's (`AccessGate::decide()`), and the kernel's access listener
 * decides the action's requirement again when it runs the controller.
 *
 * @api
 */
final class AdminRouteRegistrar
{
    /**
     * @var list<string>
     */
    private array $pageHookSuffixes = [];

    /**
     * @var array<string, array{routeBase: string, scope: string, capabilityKey: string}> page slug => its route base, the path it owns and its capability key
     */
    private array $pages = [];

    /** The body of a split render, kept from `admin_init` for the shell. */
    private ?Response $kept = null;

    /** The early entry handles one request once. */
    private bool $handled = false;

    public function __construct(
        private readonly HostComponentContextInterface $context,
        private readonly RouterInterface $router,
        private readonly RequestMatcherInterface&UrlMatcherInterface $matcher,
        private readonly HttpKernelInterface $kernel,
        private readonly AccessGate $gate,
        private readonly AccessRequirementReader $reader,
        private readonly WpCapabilityMap $capabilities,
        private readonly ExceptionRendererInterface $renderer,
        private readonly ResponseEmitterInterface $emitter = new PhpSapiEmitter(),
        private readonly ?AdminPageFallbackInterface $fallback = null,
        private readonly WpRequestFactory $requests = new WpRequestFactory(),
        private readonly ?LoggerInterface $logger = null,
    ) {}

    /**
     * Top-level menu slug: the host component name.
     */
    public function menuSlug(): string
    {
        return $this->context->componentName();
    }

    /**
     * Submenu slug: `{component}-{suffix}`.
     */
    public function submenuSlug(string $slugSuffix): string
    {
        return $this->context->componentName() . '-' . $slugSuffix;
    }

    /**
     * Register the wp-admin menu tree (call on `admin_menu`). Every page
     * renders through renderApp().
     *
     * @param list<SubMenuPage> $subPages
     *
     * @throws LogicException when a page's capability key is not in the product's capability map, or when two pages own the same route base under different keys
     */
    public function register(MenuPage $main, array $subPages): void
    {
        $mainSlug = $this->menuSlug();
        $entries = [[$mainSlug, $main->routeBase, $main->capabilityKey, $this->capabilityFor($main->capabilityKey, $mainSlug)]];

        foreach ($subPages as $sub) {
            $slug = $this->submenuSlug($sub->slugSuffix);
            $key = $sub->capabilityKey ?? $main->capabilityKey;
            $entries[] = [$slug, $sub->routeBase, $key, $this->capabilityFor($key, $slug)];
        }

        // Every key is checked before WordPress receives a page: a failed
        // registration adds no menu entry.
        $pages = $this->pages;

        foreach ($entries as [$slug, $routeBase, $key]) {
            $scope = $this->scopeOf($routeBase);

            foreach ($pages as $otherSlug => $other) {
                if ($otherSlug !== $slug && $other['scope'] === $scope && $other['capabilityKey'] !== $key) {
                    throw new LogicException(sprintf(
                        'The admin pages "%s" and "%s" own the same route base "%s" under different capability keys ("%s", "%s"): a route of that base would be reachable with either key. Give them the same key or different route bases.',
                        $otherSlug,
                        $slug,
                        $scope,
                        $other['capabilityKey'],
                        $key,
                    ));
                }
            }

            $pages[$slug] = ['routeBase' => $routeBase, 'scope' => $scope, 'capabilityKey' => $key];
        }

        $this->pages = $pages;

        $this->pageHookSuffixes[] = AdminSupport::addMenuPage(
            $main->pageTitle,
            $main->menuTitle,
            $entries[0][3],
            $mainSlug,
            [$this, 'renderApp'],
            $main->icon,
            $main->position,
        );

        foreach ($subPages as $index => $sub) {
            [$slug, , , $capability] = $entries[$index + 1];

            $suffix = AdminSupport::addSubmenuPage($mainSlug, $sub->pageTitle, $sub->menuTitle, $capability, $slug, [$this, 'renderApp']);

            if ($suffix !== false) {
                $this->pageHookSuffixes[] = $suffix;
            }
        }
    }

    /**
     * The admin early entry, called by the product kernel's `handle()` on
     * `admin_init`. It acts only when WordPress serves `admin.php` with a
     * `page` this product registered, and handles that request once, whatever
     * its method.
     */
    public function handleEarlyRequest(): void
    {
        if ($this->handled || AdminSupport::currentScript() !== 'admin.php') {
            return;
        }

        $physical = $this->requests->fromGlobals(WpSurface::Admin);
        $page = $this->queryString($physical, 'page');

        if ($page === null || !isset($this->pages[$page])) {
            return;
        }

        $this->handled = true;

        $route = $this->queryString($physical, 'route') ?? '';
        $path = $route !== '' ? '/' . trim($route, '/') : $this->pages[$page]['routeBase'];
        $request = $this->requests->forRoute($physical, $path);

        $this->send($request, $this->respond($page, $request, $path));
    }

    /**
     * The menu page callback: emits the body that handleEarlyRequest() kept
     * for the admin shell. It calls no kernel; with nothing kept it prints
     * nothing.
     */
    public function renderApp(): void
    {
        $response = $this->kept;
        $this->kept = null;

        if (!$response instanceof Response) {
            return;
        }

        try {
            $this->emitBody($response);
        } catch (Throwable $throwable) {
            $this->logger?->error('The admin page body could not be emitted: {exception}', ['exception' => $throwable]);
        }
    }

    /**
     * Registered page hook suffixes (for the consumer's asset-enqueue guard).
     *
     * @return list<string>
     */
    public function pageHookSuffixes(): array
    {
        return $this->pageHookSuffixes;
    }

    /**
     * The response for a request of a registered page: the binding of the
     * path and the route to the page, one gate decision on the page's
     * requirement joined with the matched action's, then the kernel on the
     * approved route, the fallback or the refusal.
     */
    private function respond(string $page, Request $request, string $path): Response
    {
        // A route belongs to its page. The binding runs first, before the
        // method, the gate and the fallback: a path of another page answers
        // 404 without a gate decision, so no 401 or 403 tells an existing
        // route of another page from a missing one. The path bound is the
        // request's path info, the string the matcher reads, and it must be
        // the path the request was re-targeted at: a base URL stripped from
        // it would bind and match a path the route value does not spell. A
        // CORS preflight is never served: the admin entry is same-origin, and
        // a preflight matches with the method it announces, not its own.
        $pathInfo = $request->getPathInfo();

        if ($pathInfo !== $path || !$this->belongsTo($page, $this->matchedPath($pathInfo)) || $this->isPreflight($request)) {
            return $this->notFound($request);
        }

        try {
            $request->getMethod();
        } catch (SuspiciousOperationException $suspiciousOperationException) {
            // An invalid method override: the entry answers 400 without
            // reaching the kernel or the fallback (WP-007, rule 5).
            return $this->rendered($suspiciousOperationException, $request, Response::HTTP_BAD_REQUEST, ErrorCode::resolve(Response::HTTP_BAD_REQUEST), 'Bad Request');
        }

        $parameters = null;
        $notAllowed = null;

        try {
            $parameters = $this->match($request);
        } catch (ResourceNotFoundException) {
            // No route: the fallback or the 404, after the gate.
        } catch (MethodNotAllowedException $methodNotAllowedException) {
            // The path matches routes for other methods only. A 405 would
            // list their methods: when one of them is another page's, the
            // answer is the 404 of a path that matches nothing.
            if (!$this->allowedRoutesBelongTo($page, $request, $methodNotAllowedException->getAllowedMethods())) {
                return $this->notFound($request);
            }

            $notAllowed = $methodNotAllowedException;
        } catch (Throwable $throwable) {
            // A matcher failure (a route condition that cannot be evaluated,
            // for instance) is never an uncaught throw. It is the kernel's 500
            // only when a route of this page fails on its own: a failure of
            // another page's route would tell that the route exists, so it
            // answers the 404 of a path that matches nothing.
            $this->logger?->error('The admin request could not be matched: {exception}', ['exception' => $throwable]);

            return $this->ownRoutesFail($page, $request)
                ? $this->rendered($throwable, $request, Response::HTTP_INTERNAL_SERVER_ERROR, ErrorCode::resolve(Response::HTTP_INTERNAL_SERVER_ERROR), 'Server Error')
                : $this->notFound($request);
        }

        // The matched route must belong to the page too: a pattern of another
        // page whose parameters reach into this page's route base is not
        // served under this page's key. A trailing-slash or scheme redirect
        // is never answered: its target is a front-end URL (the routed
        // request has no base URL), a scheme redirect leaves the scheme of
        // the admin, and a trailing slash cannot be spelled in the route
        // value, which the entry trims (WP-007 rule 7).
        if ($parameters !== null && (isset($parameters[RedirectingUrlMatcher::REDIRECT_URL]) || !$this->routeBelongsTo($page, $parameters))) {
            return $this->notFound($request);
        }

        $controller = $parameters !== null ? ($parameters['_controller'] ?? null) : null;

        try {
            $requirements = $this->requirementsOf($page, $controller);
        } catch (LogicException $logicException) {
            $this->logger?->error('The access of an admin route cannot be read; the request is refused.', ['exception' => $logicException]);

            return $this->refusal(new MiddagAuthorizationException('Access denied.'), $request, Response::HTTP_FORBIDDEN);
        }

        $outcome = $this->gate->decide($requirements, $request);

        if ($outcome !== AccessOutcome::Granted) {
            return match ($outcome) {
                AccessOutcome::LoginRequired => $this->refusal(new MiddagAuthenticationException('Authentication required.'), $request, Response::HTTP_UNAUTHORIZED),
                AccessOutcome::CsrfRejected => $this->refusal(new MiddagCsrfTokenMismatchException('CSRF token mismatch.'), $request, Response::HTTP_FORBIDDEN),
                default => $this->refusal(new MiddagAuthorizationException('Access denied.'), $request, Response::HTTP_FORBIDDEN),
            };
        }

        if ($notAllowed instanceof MethodNotAllowedException) {
            return $this->methodNotAllowed($request, $notAllowed);
        }

        if ($parameters === null) {
            return $this->fallback instanceof AdminPageFallbackInterface && $this->isSafe($request)
                ? $this->fallback->render($page, $path, $request)
                : $this->notFound($request);
        }

        $this->route($request, $parameters);

        // The kernel only ever receives a routed request: without the route
        // and the controller the registrar approved, its RouterListener would
        // match again, so the entry answers 404 instead.
        if (!\is_string($request->attributes->get('_route')) || $request->attributes->get('_controller') === null) {
            return $this->notFound($request);
        }

        return $this->kernel->handle($request, HttpKernelInterface::MAIN_REQUEST);
    }

    /**
     * Whether the path belongs to the page. A page owns its route base and
     * every path below it on a segment boundary (`/things` owns `/things` and
     * `/things/x`, not `/thingsx`; `/` owns every path). When several pages
     * own a path, the longest route base decides: the main page on `/` does
     * not own a sub-page's routes. Pages with the same route base share it,
     * and register() requires them to share the key. The comparison is exact
     * and case-sensitive, on the string the matcher matches.
     */
    private function belongsTo(string $page, string $path): bool
    {
        $owner = null;

        foreach ($this->pages as ['scope' => $scope]) {
            if ($this->owns($scope, $path) && ($owner === null || \strlen($scope) > \strlen($owner))) {
                $owner = $scope;
            }
        }

        return $owner !== null && $owner === $this->pages[$page]['scope'];
    }

    /**
     * Whether the matched route belongs to the page: the static prefix of its
     * pattern, which every path it matches starts with, belongs to the page.
     *
     * @param array<string, mixed> $parameters
     */
    private function routeBelongsTo(string $page, array $parameters): bool
    {
        $name = $parameters['_route'] ?? null;
        $route = \is_string($name) ? $this->router->getRoutes()->get($name) : null;

        return $route instanceof Route && $this->ownsRoute($page, $route);
    }

    private function ownsRoute(string $page, Route $route): bool
    {
        $prefix = $route->compile()->getStaticPrefix();

        return $this->belongsTo($page, $prefix === '' ? '/' : $prefix);
    }

    /**
     * Whether the matcher failure can be attributed to a route of the page:
     * the request is matched again, by a matcher of the same class over the
     * page's own routes only, on a copy of the request context. A failure
     * there is the page's; a match, a 404 or a 405 there means the failure
     * came from another page's route. A route whose pattern cannot be read
     * counts as another page's.
     */
    private function ownRoutesFail(string $page, Request $request): bool
    {
        $own = new RouteCollection();

        foreach ($this->router->getRoutes()->all() as $name => $route) {
            try {
                if ($this->ownsRoute($page, $route)) {
                    $own->add($name, $route);
                }
            } catch (Throwable) {
                // A pattern that does not compile is not attributed to the page.
            }
        }

        $context = clone $this->matcher->getContext();
        $context->fromRequest($request);

        try {
            (new RedirectingUrlMatcher($own, $context))->matchRequest($request);
        } catch (MethodNotAllowedException|ResourceNotFoundException) {
            return false;
        } catch (Throwable) {
            return true;
        }

        return false;
    }

    private function owns(string $scope, string $path): bool
    {
        return $scope === '/'
            ? str_starts_with($path, '/')
            : $path === $scope || str_starts_with($path, $scope . '/');
    }

    /**
     * The path a route base owns: one leading slash, no trailing slash.
     */
    private function scopeOf(string $routeBase): string
    {
        return '/' . trim($routeBase, '/');
    }

    /**
     * The string Symfony's `UrlMatcher::match()` matches for a path info: the
     * path decoded once, and `/` for an empty one. Ownership is decided on
     * this string, so an encoded segment cannot reach another page's route.
     */
    private function matchedPath(string $path): string
    {
        $decoded = rawurldecode($path);

        return $decoded === '' ? '/' : $decoded;
    }

    /**
     * The 404 of a path or a route outside the page: the router's not-found
     * error (a `NotFoundHttpException` over a `ResourceNotFoundException`)
     * rendered by the framework renderer with the status, code and text the
     * kernel's exception listener gives it for the router's 404. One response
     * for every such request, whether a route exists there or not.
     */
    private function notFound(Request $request): Response
    {
        $exception = new NotFoundHttpException('No route found.', new ResourceNotFoundException('No route found.'));

        return $this->rendered($exception, $request, Response::HTTP_NOT_FOUND, ErrorCode::resolve(Response::HTTP_NOT_FOUND), Response::$statusTexts[Response::HTTP_NOT_FOUND]);
    }

    /**
     * The page's requirement (login and its capability key) joined with the
     * action's own `#[Auth]`, with the action's `#[Csrf]`. A request that
     * matches no route carries the page's requirement alone.
     */
    private function requirementsOf(string $page, mixed $controller): AccessRequirements
    {
        $action = match (true) {
            \is_array($controller) && \count($controller) === 2 && \is_string($controller[1]) && (\is_string($controller[0]) || \is_object($controller[0])) => $this->reader->forAction($controller[0], $controller[1]),
            \is_string($controller) && str_contains($controller, '::') => $this->reader->forAction(...explode('::', $controller, 2)),
            \is_string($controller) && $controller !== '' => $this->reader->forAction($controller, '__invoke'),
            $controller === null => AccessRequirements::undeclared(),
            default => throw new LogicException(sprintf('The admin route of page "%s" names a controller the access reader cannot read.', $page)),
        };

        $requirements = [CapabilityRequirement::from($this->pages[$page]['capabilityKey'])];

        if ($action->source === AccessSource::Declared) {
            array_push($requirements, ...$action->requirements);
        }

        return (new AccessRequirements(true, $requirements, AccessSource::Declared))->withCsrf($action->csrfExempt, $action->csrfTokenId);
    }

    /**
     * The match of the kernel's own URL matcher for the request, on the
     * shared request context synced from the request as the kernel's
     * `RouterListener` syncs it: route conditions read this request, and a
     * trailing-slash or scheme mismatch is the matcher's redirect.
     *
     * @return array<string, mixed>
     *
     * @throws MethodNotAllowedException|ResourceNotFoundException|Throwable
     */
    private function match(Request $request): array
    {
        $this->matcher->getContext()->fromRequest($request);

        return $this->matcher->matchRequest($request);
    }

    /**
     * Whether every route the path matches for one of the allowed methods
     * belongs to the page. A match that fails for an allowed method is read
     * as foreign, so the doubt answers 404. The shared context is synced from
     * the request again afterwards.
     *
     * @param list<string> $methods
     */
    private function allowedRoutesBelongTo(string $page, Request $request, array $methods): bool
    {
        $context = $this->matcher->getContext();

        try {
            foreach ($methods as $method) {
                $context->setMethod($method);

                try {
                    $parameters = $this->matcher->matchRequest($request);
                } catch (Throwable) {
                    return false;
                }

                if (!$this->routeBelongsTo($page, $parameters)) {
                    return false;
                }
            }
        } finally {
            $context->fromRequest($request);
        }

        return true;
    }

    /**
     * Write the approved match into the request's attributes with Symfony's
     * own `RouterListener`, fed the registrar's match instead of a matcher:
     * the attributes (route, controller, parameters, `_route_params`, a
     * route mapping) are exactly the ones the kernel's listener would set,
     * and the kernel's listener then skips matching (`_controller` is set).
     *
     * @param array<string, mixed> $parameters
     */
    private function route(Request $request, array $parameters): void
    {
        $approved = new readonly class($parameters) implements RequestMatcherInterface {
            /**
             * @param array<string, mixed> $parameters
             */
            public function __construct(private array $parameters) {}

            /**
             * @return array<string, mixed>
             */
            public function matchRequest(Request $request): array
            {
                return $this->parameters;
            }
        };

        (new RouterListener($approved, new RequestStack(), $this->matcher->getContext(), debug: false))
            ->onKernelRequest(new RequestEvent($this->kernel, $request, HttpKernelInterface::MAIN_REQUEST));
    }

    /**
     * A CORS preflight: a real `OPTIONS` with `Origin` and
     * `Access-Control-Request-Method`.
     */
    private function isPreflight(Request $request): bool
    {
        return $request->getRealMethod() === 'OPTIONS'
            && $request->headers->get('Origin') !== null
            && $request->headers->get('Access-Control-Request-Method') !== null;
    }

    /**
     * The 405 of a path whose routes, all of this page, take other methods:
     * the router's error rendered as the kernel's exception listener renders
     * it, with its `Allow` header.
     */
    private function methodNotAllowed(Request $request, MethodNotAllowedException $previous): Response
    {
        $exception = new MethodNotAllowedHttpException($previous->getAllowedMethods(), 'No route found: Method Not Allowed.', $previous);
        $response = $this->rendered($exception, $request, Response::HTTP_METHOD_NOT_ALLOWED, ErrorCode::resolve(Response::HTTP_METHOD_NOT_ALLOWED), Response::$statusTexts[Response::HTTP_METHOD_NOT_ALLOWED]);
        $response->headers->add($exception->getHeaders());

        return $response;
    }

    /**
     * An error rendered by the framework renderer the kernel renders its own
     * errors with, with the `Vary: X-Inertia` the kernel's Inertia listener
     * adds to every kernel response, so an error of the entry and the same
     * error of the kernel carry the same header.
     */
    private function rendered(Throwable $throwable, Request $request, int $status, string $code, string $message): Response
    {
        $response = $this->renderer->render($throwable, $request, $status, $code, $message, ExpectsJson::check($request));
        $vary = $response->getVary();

        if (!\in_array('X-Inertia', $vary, true)) {
            $vary[] = 'X-Inertia';
            $response->setVary($vary);
        }

        return $response;
    }

    /**
     * A refusal of the gate, rendered by the framework renderer the kernel
     * renders its own refusals with, so the status and the error code are the
     * same as the kernel's.
     */
    private function refusal(MiddagException $exception, Request $request, int $status): Response
    {
        $code = ErrorCode::resolve($status, $exception->getErrorCode());

        return $this->rendered($exception, $request, $status, $code, $exception->getMessage());
    }

    /**
     * Emit the response: split a shell render, or emit it whole, terminate
     * the kernel and end the request (WP-007, rule 13).
     */
    private function send(Request $request, Response $response): void
    {
        if ($this->isShellRender($request, $response)) {
            try {
                $this->emitHead($response);
            } catch (Throwable $throwable) {
                $this->logger?->error('The admin page headers could not be emitted: {exception}', ['exception' => $throwable]);
            }

            $this->kept = $response;
            HookSupport::addAction('shutdown', function () use ($request, $response): void {
                $this->terminate($request, $response);
            });

            return;
        }

        try {
            $this->emitHead($response);
            $this->emitBody($response);
        } catch (Throwable $throwable) {
            $this->logger?->error('The admin response could not be emitted: {exception}', ['exception' => $throwable]);
        }

        $this->terminate($request, $response);
        $this->emitter->terminate();
    }

    /**
     * A 200 HTML page for a safe, non-Inertia request: the only response the
     * admin shell wraps.
     */
    private function isShellRender(Request $request, Response $response): bool
    {
        if ($response->getStatusCode() !== Response::HTTP_OK
            || !$this->isSafe($request)
            || $request->headers->get('X-Inertia') !== null
            || $response instanceof StreamedResponse
            || $response instanceof BinaryFileResponse) {
            return false;
        }

        $type = $response->headers->get('Content-Type');

        return $type === null || str_starts_with(strtolower(trim($type)), 'text/html');
    }

    /**
     * Safe only when both the effective and the real method are safe
     * (FW-021): a method override never makes a POST safe.
     */
    private function isSafe(Request $request): bool
    {
        try {
            return $request->isMethodSafe() && \in_array($request->getRealMethod(), ['GET', 'HEAD'], true);
        } catch (SuspiciousOperationException) {
            return false;
        }
    }

    private function terminate(Request $request, Response $response): void
    {
        if (!$this->kernel instanceof TerminableInterface) {
            return;
        }

        try {
            $this->kernel->terminate($request, $response);
        } catch (Throwable $throwable) {
            $this->logger?->error('The kernel failed to terminate an admin request: {exception}', ['exception' => $throwable]);
        }
    }

    /**
     * Status, headers and cookies, through the emitter's replace policy.
     */
    private function emitHead(Response $response): void
    {
        $this->emitter->status($response->getStatusCode());

        foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            foreach ($values as $value) {
                $this->emitter->header((string) $name, (string) $value);
            }
        }

        foreach ($response->headers->getCookies() as $cookie) {
            $this->emitter->header('Set-Cookie', (string) $cookie);
        }
    }

    /**
     * The body: a buffered body through the emitter, a streamed or file body
     * through sendContent() so it streams.
     */
    private function emitBody(Response $response): void
    {
        if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            $response->sendContent();

            return;
        }

        $body = $response->getContent();

        if ($body !== false && $body !== '') {
            $this->emitter->write($body);
        }
    }

    /**
     * The WordPress capability a page's key maps to.
     *
     * @throws LogicException when the key is not in the product's capability map
     */
    private function capabilityFor(string $key, string $slug): string
    {
        return $this->capabilities->capabilityFor($key) ?? throw new LogicException(sprintf(
            'The admin page "%s" declares the capability key "%s", which is not in the capability map of the product: map it in WpProductOptions; there is no default capability.',
            $slug,
            $key,
        ));
    }

    /**
     * A string query value of the request, or null when absent or not a string.
     */
    private function queryString(Request $request, string $key): ?string
    {
        $value = $request->query->all()[$key] ?? null;

        return \is_string($value) && $value !== '' ? $value : null;
    }
}
