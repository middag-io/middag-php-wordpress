<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Admin;

use Closure;
use Middag\Framework\Http\Contract\HttpKernelInterface;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\WordPress\Http\Contract\ResponseEmitterInterface;
use Middag\WordPress\Http\Contract\RouterInterface;
use Middag\WordPress\Http\ControllerMethodOrigin;
use Middag\WordPress\Http\Inertia\InertiaAdapter;
use Middag\WordPress\Http\Security\CsrfGuard;
use Middag\WordPress\Http\WpHttpKernel;
use Middag\WordPress\Security\Attribute\Nonce;
use Middag\WordPress\Support\AdminSupport;
use Middag\WordPress\Support\SanitizeSupport;
use Middag\WordPress\Support\SecuritySupport;
use Middag\WordPress\Support\UserSupport;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;

/**
 * Admin routing surface: registers a wp-admin menu tree whose pages all render
 * through one dispatch pipeline — the current page/route resolves against the
 * adapter {@see RouterInterface} route collection (controller-declared
 * `#[Route]` attributes or imperative registrations) and executes through the
 * framework HTTP kernel, inheriting its middleware pipeline and the
 * `#[Auth]`/`#[Middleware]`/`#[Nonce]` attributes.
 *
 * Generalizes the pattern each MIDDAG plugin used to hand-roll: the menu slug
 * derives from the host component name (no brand literal), unmatched routes
 * flow through the injected fallback (so the lib forces neither Inertia nor a
 * "Dashboard" page), and responses are emitted through the injected
 * {@see ResponseEmitterInterface} so the previously untestable header/echo
 * paths stay assertable. All wp-admin calls go through {@see AdminSupport}.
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
     * @var list<string>
     */
    private array $pageSlugs = [];

    /**
     * @var array<string, string> page slug => route base
     */
    private array $routeBases = [];

    /**
     * @var array<string, string> page slug => required capability
     */
    private array $capabilities = [];

    /**
     * Capability enforced for a page not present in {@see self::$capabilities}
     * (defense-in-depth default; overwritten by the main menu's capability on
     * register()). Fail-closed to WordPress's admin default.
     */
    private string $defaultCapability = 'manage_options';

    private readonly Closure $fallback;

    /**
     * @param callable(string, string): void $fallback runs when no route matches;
     *                                                 receives (page slug, resolved path)
     */
    public function __construct(
        private readonly HostComponentContextInterface $context,
        private readonly RouterInterface $router,
        private readonly HttpKernelInterface $kernel,
        private readonly ResponseEmitterInterface $emitter,
        callable $fallback,
    ) {
        $this->fallback = Closure::fromCallable($fallback);
    }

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
     * Register the wp-admin menu tree. Every page renders through renderApp().
     *
     * @param list<SubMenuPage> $subPages
     */
    public function register(MenuPage $main, array $subPages): void
    {
        $mainSlug = $this->menuSlug();
        $this->pageSlugs[] = $mainSlug;
        $this->routeBases[$mainSlug] = $main->routeBase;
        $this->capabilities[$mainSlug] = $main->capability;
        $this->defaultCapability = $main->capability;

        $this->pageHookSuffixes[] = AdminSupport::addMenuPage(
            $main->pageTitle,
            $main->menuTitle,
            $main->capability,
            $mainSlug,
            [$this, 'renderApp'],
            $main->icon,
            $main->position,
        );

        foreach ($subPages as $sub) {
            $subSlug = $this->submenuSlug($sub->slugSuffix);
            $this->pageSlugs[] = $subSlug;
            $this->routeBases[$subSlug] = $sub->routeBase;
            $this->capabilities[$subSlug] = $sub->capability ?? $main->capability;

            $suffix = AdminSupport::addSubmenuPage(
                $mainSlug,
                $sub->pageTitle,
                $sub->menuTitle,
                $sub->capability ?? $main->capability,
                $subSlug,
                [$this, 'renderApp'],
            );

            if ($suffix !== false) {
                $this->pageHookSuffixes[] = $suffix;
            }
        }
    }

    /**
     * wp-admin page render callback: reads the current page/route/method from
     * the request at this boundary, then dispatches. The response body is
     * written inside the admin shell (no termination).
     */
    public function renderApp(): void
    {
        $this->respondToCurrentRequest(terminate: false);
    }

    /**
     * Early Inertia XHR interceptor (wire on `admin_init`): if this is an Inertia
     * request for one of this registrar's pages, render and terminate before
     * WordPress emits the admin HTML shell.
     */
    public function handleInertiaRequest(): void
    {
        if (!InertiaAdapter::isInertiaRequest($_SERVER)) {
            return;
        }

        $page = $this->requestString($_GET, 'page');
        if (!in_array($page, $this->pageSlugs, true)) {
            return;
        }

        $this->respondToCurrentRequest(terminate: true);
    }

    /**
     * Resolve a page/route/method to a route and execute it through the HTTP
     * kernel, falling back to the injected callable when nothing matches.
     *
     * CSRF is on by default: every method except GET, HEAD and OPTIONS must carry
     * the component nonce ({@see CsrfGuard::nonceAction()}, shared with the SPA
     * as `csrf_token`) in the `X-WP-Nonce` header or the `_wpnonce` field, or
     * it is answered with a 403 and never reaches the controller. A controller
     * action (or class) that declares `#[Nonce('action')]` needs that nonce
     * instead; `#[Nonce(require: false)]` opts it out explicitly, but only on a
     * method the concrete class declares itself (an inherited or trait method's
     * opt-out is ignored). A POST overridden to a safe method still needs it. The fallback
     * runs without a CSRF check, so it must only render; a state change on GET
     * is the consumer's responsibility.
     */
    public function dispatch(string $page, string $route, string $method): void
    {
        $path = $route !== '' ? '/' . trim($route, '/') : ($this->routeBases[$page] ?? '/');

        // The request is built first so that matching and the CSRF check use
        // the method the kernel will see: Symfony applies an
        // X-HTTP-Method-Override header to a POST (and `_method` when the
        // application enables it), so the raw REQUEST_METHOD may differ.
        try {
            $request = $this->psrRequest($method, $path);
            $effectiveMethod = strtoupper($request->getMethod());
        } catch (SuspiciousOperationException) {
            // An invalid method override: fail closed, never reach the kernel or the fallback.
            $this->rejectCsrf();

            return;
        }

        $parameters = $this->match($path, $effectiveMethod);

        if ($parameters === null) {
            ($this->fallback)($page, $path);

            return;
        }

        if (!$this->passesCsrf($method, $effectiveMethod, $parameters['_controller'] ?? null, $request)) {
            $this->rejectCsrf();

            return;
        }

        $this->emit($this->kernel->handle($request));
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
     * Shared body of renderApp()/handleInertiaRequest(): capability gate at the
     * WordPress boundary (renderApp() is also reachable through admin_init and
     * admin-ajax.php, where WP's own menu gate never runs — fail-closed), then
     * dispatch; optionally terminate (Inertia XHR path, which must pre-empt the
     * admin shell).
     */
    private function respondToCurrentRequest(bool $terminate): void
    {
        $page = $this->requestString($_GET, 'page', $this->menuSlug());

        if (!$this->userCanAccess($page)) {
            return;
        }

        $route = $this->requestString($_GET, 'route');
        $method = $this->requestString($_SERVER, 'REQUEST_METHOD', 'GET');

        $this->dispatch($page, $route, $method);

        if ($terminate) {
            $this->emitter->terminate();
        }
    }

    /**
     * The parameters of the route that matches this path/method, or null.
     * Matching runs here (and again inside the kernel) so the no-match case
     * can flow to the fallback instead of a kernel 404, and so the CSRF check
     * can read the attributes of the matched controller.
     *
     * @return null|array<string, mixed>
     */
    private function match(string $path, string $method): ?array
    {
        $context = clone ($this->router->getContext() ?? new RequestContext());
        $context->setMethod($method);

        try {
            return (new UrlMatcher($this->router->getRoutes(), $context))->match($path);
        } catch (MethodNotAllowedException|ResourceNotFoundException) {
            return null;
        }
    }

    /**
     * Whether the request may reach the kernel. GET, HEAD and OPTIONS always
     * pass. Any other method needs the nonce the matched action declares with
     * `#[Nonce('action')]` (read from its `param` field, then the `X-WP-Nonce`
     * header, as {@see WpHttpKernel} reads it), no
     * nonce when the action opts out with `#[Nonce(require: false)]`, and the
     * component nonce otherwise. The check runs here whatever kernel is
     * injected, so it does not depend on the kernel reading `#[Nonce]`.
     */
    private function passesCsrf(string $rawMethod, string $effectiveMethod, mixed $controller, ServerRequestInterface $request): bool
    {
        // Judged by the raw request method too: a POST overridden to a safe
        // method is still a POST, so it needs the nonce.
        if (!CsrfGuard::isMutating($rawMethod) && !CsrfGuard::isMutating($effectiveMethod)) {
            return true;
        }

        $declared = $this->declaredNonce($controller);
        $server = $request->getServerParams();
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];

        if (!$declared instanceof Nonce) {
            return SecuritySupport::verifyNonce(
                CsrfGuard::extractNonce($server, $body),
                CsrfGuard::nonceAction($this->context->componentName()),
            );
        }

        if (!$declared->require) {
            return true;
        }

        $value = $body[$declared->param] ?? $server['HTTP_X_WP_NONCE'] ?? null;

        return SecuritySupport::verifyNonce(is_string($value) && $value !== '' ? $value : null, $declared->action);
    }

    /**
     * The `#[Nonce]` of the matched controller action, or of its class when
     * the action has none (method wins over class); null when neither has one
     * or the controller is not a class method (a closure, for example).
     */
    private function declaredNonce(mixed $controller): ?Nonce
    {
        if (is_string($controller) && str_contains($controller, '::')) {
            $controller = explode('::', $controller, 2);
        }

        if (!is_array($controller) || !isset($controller[0], $controller[1]) || !is_string($controller[1])) {
            return null;
        }

        $class = is_object($controller[0]) ? $controller[0]::class : $controller[0];

        if (!is_string($class) || !class_exists($class)) {
            return null;
        }

        $attributes = method_exists($class, $controller[1])
            ? (new ReflectionMethod($class, $controller[1]))->getAttributes(Nonce::class)
            : [];

        // An opt-out only counts on a method the concrete class declares in its
        // own body; an inherited or trait method's opt-out is ignored (a named
        // nonce, which protects, is kept).
        if ($attributes !== [] && !$attributes[0]->newInstance()->require && !ControllerMethodOrigin::isDeclaredInBody($class, $controller[1])) {
            $attributes = [];
        }

        if ($attributes === []) {
            $attributes = (new ReflectionClass($class))->getAttributes(Nonce::class);
        }

        return $attributes === [] ? null : $attributes[0]->newInstance();
    }

    /**
     * The 403 answer to a mutating request without a valid nonce, through the
     * emitter seam, with the same envelope as {@see CsrfGuard}.
     */
    private function rejectCsrf(): void
    {
        $this->emitter->status(CsrfGuard::STATUS_FORBIDDEN);
        $this->emitter->header('Content-Type', 'application/json');
        $this->emitter->write((string) wp_json_encode(CsrfGuard::failurePayload(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR));
    }

    /**
     * Build the PSR-7 request the kernel dispatches: the current request's
     * query/body/cookies/files/server, re-targeted at the synthetic admin
     * route path (the kernel matches paths, not `admin.php?page=...&route=...`).
     */
    private function psrRequest(string $method, string $path): ServerRequestInterface
    {
        $base = Request::createFromGlobals();

        $request = Request::create(
            $path,
            $method,
            strtoupper($method) === 'GET' ? $base->query->all() : $base->request->all(),
            $base->cookies->all(),
            $base->files->all(),
            $base->server->all(),
            $base->getContent(),
        );

        $psr17 = new Psr17Factory();

        return (new PsrHttpFactory($psr17, $psr17, $psr17, $psr17))->createRequest($request);
    }

    /**
     * Emit a PSR-7 response through the emitter seam (status, headers, body).
     */
    private function emit(ResponseInterface $response): void
    {
        $this->emitter->status($response->getStatusCode());

        foreach ($response->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                $this->emitter->header($name, $value);
            }
        }

        $body = (string) $response->getBody();

        if ($body !== '') {
            $this->emitter->write($body);
        }
    }

    /**
     * Whether the current user may access $page, checked against the page's
     * registered capability (or the default when the page is unknown). Reads
     * through {@see UserSupport::currentUserCan()}, which fail-closes to false
     * when WordPress is absent.
     */
    private function userCanAccess(string $page): bool
    {
        return UserSupport::currentUserCan($this->capabilities[$page] ?? $this->defaultCapability);
    }

    /**
     * Read a sanitized string from a request superglobal, or $default when the
     * key is absent or not a string (defends against array-valued params).
     *
     * @param array<string, mixed> $source
     */
    private function requestString(array $source, string $key, string $default = ''): string
    {
        $value = $source[$key] ?? null;

        return is_string($value) ? SanitizeSupport::text($value) : $default;
    }
}
