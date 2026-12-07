<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Routing;

use Closure;
use InvalidArgumentException;
use LogicException;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\AccessSource;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\EntryResponder;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpResponseEmitter;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Support\HookSupport;
use Middag\WordPress\Support\RewriteSupport;
use Middag\WordPress\Support\SanitizeSupport;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Throwable;
use WP;

/**
 * The front entry of a plugin (WP-008 rules 20 to 22), the third routing
 * surface beside the REST registrars and the admin
 * {@see AdminRouteRegistrar}.
 *
 * - **`addRoute()`** has the shape of the router surface: a Symfony path, the
 *   controller and its action, the captures' requirements and the methods,
 *   never empty. The route joins the router's collection, marked as a front
 *   route, so the admin entry never serves it. Access is the action's own
 *   declaration, read by the kernel's gate: no `#[Auth]` requires login,
 *   `#[Auth(login: false)]` in the concrete body opens it, and a route that
 *   requires login with no capability is refused here, as every surface
 *   refuses it (rule 4). Routes are bound at boot: a call after
 *   {@see register()} is a `LogicException`.
 * - **`register()` on `init`** exposes the plugin's query variable and adds
 *   one rewrite rule per route, derived from its path and requirements, with
 *   the target `index.php?<queryVar>=<name>`. It stores a fingerprint of the
 *   rules in the option `<component>_rewrite_fingerprint` and flushes the
 *   rewrite rules once (soft) when the fingerprint changed or a rule is
 *   missing from the stored `rewrite_rules`: after the activation (which
 *   deletes the fingerprint, {@see WpKernel::activate()}), after an update
 *   that changes the routes, and after a flush that ran without the plugin.
 * - **{@see dispatch()} on `template_redirect`**, called by the plugin
 *   kernel's `handle()` only, acts when WordPress matched one of this
 *   plugin's rules: `$wp->matched_rule` equals the route's rule and the
 *   exact key of the plugin's query variable names the route in
 *   `$wp->matched_query`. A query variable never selects a route or a
 *   capture: WordPress fills `query_vars` from `$_POST` and `$_GET` too, so a
 *   request that sends `?<queryVar>=<name>` without the rule having matched
 *   falls through to WordPress. The request is built once by
 *   {@see WpRequestFactory} for the path WordPress matched (`$wp->request`),
 *   matched by Symfony against that one route (captures, methods: a wrong
 *   method answers 405), and handed to the kernel with the route approved,
 *   whose access listener decides with the gate before any argument is
 *   resolved. The response is emitted and the request ends.
 *
 * With plain permalinks WordPress matches no rewrite rule, so no front route
 * is served.
 *
 * @api
 */
final class PublicRouteRegistrar
{
    /** The route option that marks a front route in the router's collection. */
    public const string FRONT_OPTION = '_wp_front_route';

    /** The route names a rewrite target can carry unencoded. */
    private const string NAME_PATTERN = '/^[A-Za-z0-9_.\-]+$/';

    /**
     * @var array<string, string> route name => its rewrite regex
     */
    private array $rules = [];

    /**
     * @var array<string, Route> route name => the route addRoute() built
     */
    private array $routes = [];

    private readonly string $queryVar;

    private readonly string $fingerprintOption;

    private readonly EntryResponder $responder;

    private bool $registered = false;

    private bool $handled = false;

    /** The type of the handling: main for the serving plugin only. */
    private int $type = HttpKernelInterface::SUB_REQUEST;

    private readonly string $component;

    /**
     * @param null|Closure(): never $end @internal test seam: ends the request after the emit and the terminate; `exit` by default; a plugin leaves it at its default
     */
    public function __construct(
        HostComponentContextInterface $context,
        private readonly WpRouter $router,
        private readonly HttpKernelInterface $kernel,
        private readonly AccessRequirementReader $reader,
        ExceptionRendererInterface $renderer,
        private readonly LoggerInterface $logger,
        ?WpResponseEmitter $emitter = null,
        private readonly WpRequestFactory $requests = new WpRequestFactory(),
        private readonly ?WpAuthenticator $authenticator = null,
        ?Closure $end = null,
    ) {
        // sanitize_key keeps [a-z0-9_-]; collapse '-' to '_' so the query var is
        // a single valid identifier, then suffix '_route' to namespace it.
        $slug = str_replace('-', '_', SanitizeSupport::key($context->componentName()));
        $this->queryVar = $slug . '_route';
        $this->fingerprintOption = $context->componentName() . '_rewrite_fingerprint';
        $this->component = $context->componentName();
        $this->responder = new EntryResponder($renderer, $emitter ?? new WpResponseEmitter($logger), $end);
    }

    /**
     * The number of front routes added, for the permalink check of the boot
     * report and `doctor`.
     *
     * @internal
     */
    public function routeCount(): int
    {
        return \count($this->routes);
    }

    /**
     * Add a front route.
     *
     * @param string                $path         a Symfony path below the root (`/orders/{id}`)
     * @param class-string          $controller   the controller service
     * @param array<string, string> $requirements capture => regex
     * @param list<string>          $methods      the methods the route takes; never empty
     *
     * @throws InvalidArgumentException when the name, the path or the methods are not usable
     * @throws LogicException           after register(), for a name the router already holds, a rewrite rule another front route holds, an action that is not a public instance method, or an action that requires login and declares no capability
     */
    public function addRoute(string $name, string $path, string $controller, string $method, array $requirements, array $methods): void
    {
        if ($this->registered) {
            throw new LogicException(sprintf('The front route "%s" is added after register(): front routes are bound at boot, before the rewrite rules are registered.', $name));
        }

        if ($methods === []) {
            throw new InvalidArgumentException(sprintf('The front route "%s" declares no method; list the methods it takes.', $name));
        }

        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException(sprintf('The front route name "%s" may only hold letters, digits, "_", "." and "-".', $name));
        }

        if ($this->router->getRoutes()->get($name) instanceof Route) {
            throw new LogicException(sprintf('The router already holds a route named "%s"; a front route never replaces another route.', $name));
        }

        $this->assertAction($name, $controller, $method);

        $route = new Route(
            path: $path,
            defaults: ['_controller' => [$controller, $method]],
            requirements: $requirements,
            options: [self::FRONT_OPTION => true],
            methods: $methods,
        );

        $regex = $this->ruleOf($name, $route);
        $holder = array_search($regex, $this->rules, true);

        if (\is_string($holder)) {
            throw new LogicException(sprintf('The front route "%s" has the rewrite rule of the front route "%s"; WordPress keeps one rule per regex, so one of them could never be reached. Declare one route for the path with every method it takes.', $name, $holder));
        }

        $this->router->getRoutes()->add($name, $route);
        $this->rules[$name] = $regex;
        $this->routes[$name] = $route;
    }

    /**
     * The per-component query var name that carries the matched route name.
     */
    public function queryVar(): string
    {
        return $this->queryVar;
    }

    /**
     * Wire the front routing (call once, on `init`): expose the query var,
     * add a rewrite rule per route and flush the rules when their fingerprint
     * changed or one of them is missing. It hooks no dispatcher: the plugin
     * kernel's `handle()` on `template_redirect` dispatches.
     *
     * @throws LogicException on a second call
     */
    public function register(): void
    {
        if ($this->registered) {
            throw new LogicException('The front routes are registered once per request.');
        }

        $this->registered = true;

        HookSupport::addFilter('query_vars', [$this, 'registerQueryVar']);
        HookSupport::addFilter('redirect_canonical', [$this, 'keepTheMatchedPath']);

        foreach ($this->rules as $name => $regex) {
            RewriteSupport::addRule($regex, $this->target($name), 'top');
        }

        $this->flushWhenStale();
    }

    /**
     * `query_vars` filter callback: make the component's route var public.
     *
     * @param list<string> $vars
     *
     * @return list<string>
     */
    public function registerQueryVar(array $vars): array
    {
        $vars[] = $this->queryVar;

        return $vars;
    }

    /**
     * `redirect_canonical` filter callback: no canonical redirect for a path
     * that matched one of this plugin's rules. WordPress runs
     * `redirect_canonical()` on `template_redirect` before the plugin's
     * entry, and under a permalink structure that ends with a slash it would
     * answer a route's path with a 301 to the same path with a slash, which
     * a browser follows with a GET whatever the method was. The route's own
     * status, from the gate or the action, is the answer.
     *
     * @internal called through the `redirect_canonical` filter only
     */
    public function keepTheMatchedPath(mixed $redirect): mixed
    {
        $wp = $GLOBALS['wp'] ?? null;

        return $wp instanceof WP && $this->matchedRoute($wp) !== null ? false : $redirect;
    }

    /**
     * The front entry, called by the plugin kernel's `handle()` on
     * `template_redirect`. It acts only when WordPress matched one of this
     * plugin's rules, and then answers the request and ends it; otherwise
     * WordPress renders its own template.
     */
    public function dispatch(): void
    {
        if ($this->handled) {
            return;
        }

        $wp = $GLOBALS['wp'] ?? null;
        $name = $wp instanceof WP ? $this->matchedRoute($wp) : null;

        if ($name === null || !$wp instanceof WP) {
            return;
        }

        $this->handled = true;
        // The rule WordPress matched is this plugin's: the first such claim
        // of the request is its main request (WP-011).
        $this->type = WpKernel::claimMainRequest($this->component) ? HttpKernelInterface::MAIN_REQUEST : HttpKernelInterface::SUB_REQUEST;

        $physical = $this->requests->fromGlobals(WpSurface::Front);
        $request = $this->requests->forRoute($physical, '/' . ltrim((string) $wp->request, '/'));

        $this->send($request, $this->respond($name, $request));
    }

    /**
     * @return array<string, string> route name => rewrite regex
     */
    public function getRegisteredRoutes(): array
    {
        return $this->rules;
    }

    /**
     * The route WordPress matched for this plugin: the rule WordPress
     * matched is this route's own, and the exact key of the plugin's query
     * variable in the query of that rule names it. Never the request's query
     * variables, which the client fills.
     */
    private function matchedRoute(WP $wp): ?string
    {
        // Both are null until WordPress matched a rule (class-wp.php declares
        // them without a default).
        $rule = $wp->matched_rule;
        $query = $wp->matched_query;

        if (!\is_string($rule) || !\is_string($query) || $rule === '') {
            return null;
        }

        parse_str($query, $vars);
        $name = $vars[$this->queryVar] ?? null;

        if (!\is_string($name) || !isset($this->rules[$name]) || $this->rules[$name] !== $rule) {
            return null;
        }

        return $name;
    }

    /**
     * The response of a matched front route: Symfony's match of the path
     * against the route addRoute() built, then the kernel on the approved
     * route. The kernel's access listener decides with the gate. The route
     * is never looked up by name in the router, where a later route of the
     * same name (an admin route, which relies on the page capability the
     * admin entry adds) would replace it.
     */
    private function respond(string $name, Request $request): Response
    {
        $route = $this->routes[$name] ?? null;

        if (!$route instanceof Route) {
            return $this->responder->notFound($request);
        }

        $own = new RouteCollection();
        $own->add($name, $route);

        $context = (new RequestContext())->fromRequest($request);

        try {
            $parameters = (new UrlMatcher($own, $context))->matchRequest($request);
        } catch (MethodNotAllowedException $methodNotAllowedException) {
            return $this->responder->methodNotAllowed($request, $methodNotAllowedException);
        } catch (ResourceNotFoundException) {
            return $this->responder->notFound($request);
        } catch (Throwable $throwable) {
            $this->logger->error('The front request could not be matched: {exception}', ['exception' => $throwable]);

            return $this->responder->serverError($throwable, $request);
        }

        // An authentication error WordPress recorded outside the closed list
        // is an unknown host state: a logged 500, never the "not
        // authenticated" the kernel's gate would read from it (WP-008, rule 7).
        try {
            $this->authenticator?->assertKnownHostState();
        } catch (Throwable $throwable) {
            $this->logger->critical('The host state of a front request is unknown; the request answers 500.', ['exception' => $throwable]);

            return $this->responder->serverError($throwable, $request);
        }

        try {
            ApprovedRoute::write($request, $parameters, $this->kernel, $context);

            return $this->kernel->handle($request, $this->type);
        } catch (Throwable $throwable) {
            $this->logger->error('The front route failed outside the kernel: {exception}', ['exception' => $throwable]);

            return $this->responder->serverError($throwable, $request);
        }
    }

    /**
     * Emit the response, terminate the kernel and end the request.
     */
    private function send(Request $request, Response $response): void
    {
        try {
            $this->responder->head($response);
            $this->responder->body($response);
        } catch (Throwable $throwable) {
            $this->logger->error('The front response could not be emitted: {exception}', ['exception' => $throwable]);
        }

        // A sub-request calls no terminate (WP-007, rule 3).
        if ($this->kernel instanceof TerminableInterface && $this->type === HttpKernelInterface::MAIN_REQUEST) {
            try {
                $this->kernel->terminate($request, $response);
            } catch (Throwable $throwable) {
                $this->logger->error('The kernel failed to terminate a front request: {exception}', ['exception' => $throwable]);
            }
        }

        $this->responder->end();
    }

    /**
     * The action is a public instance method, neither the constructor nor a
     * magic method other than `__invoke()`, and a route that is not public
     * declares a capability: on WordPress any visitor can be a logged-in
     * user (WP-008, rule 4).
     */
    private function assertAction(string $name, string $controller, string $method): void
    {
        $route = sprintf('"%s" (%s::%s())', $name, $controller, $method);

        if (!method_exists($controller, $method)) {
            throw new LogicException(sprintf('The front route %s names an action that does not exist.', $route));
        }

        $reflection = new ReflectionMethod($controller, $method);
        $action = $reflection->getName();

        if (!$reflection->isPublic() || $reflection->isStatic() || $reflection->isConstructor() || ($action !== '__invoke' && str_starts_with($action, '__'))) {
            throw new LogicException(sprintf('The front route %s names a method that is not an action; an action is a public instance method, neither the constructor nor a magic method other than __invoke().', $route));
        }

        $requirements = $this->reader->forAction($controller, $method);

        if ($requirements->source !== AccessSource::OptOut && $requirements->requirements === []) {
            throw new LogicException(sprintf('The front route %s requires login and declares no capability; on WordPress any visitor can be a logged-in user. Declare #[Auth(capabilities: [...])] with a key of the capability map, or #[Auth(login: false)] for a public route.', $route));
        }
    }

    /**
     * The rewrite regex of a route: its compiled path, from the first segment
     * (WordPress matches the path without its leading slash), each capture as
     * a non-capturing group of its requirement, an optional trailing slash and
     * the end anchor. WordPress wraps it in `#^...#`, so every `#` is escaped.
     *
     * @throws InvalidArgumentException for the root path or an optional capture
     */
    private function ruleOf(string $name, Route $route): string
    {
        foreach ($route->compile()->getPathVariables() as $variable) {
            if ($route->hasDefault($variable)) {
                throw new InvalidArgumentException(sprintf('The front route "%s" has the optional capture "%s"; a rewrite rule needs every capture of the path.', $name, $variable));
            }
        }

        $regex = '';

        foreach (array_reverse($route->compile()->getTokens()) as $token) {
            if ($token[0] === 'text') {
                $regex .= preg_quote((string) $token[1], '#');

                continue;
            }

            $regex .= preg_quote((string) $token[1], '#') . '(?:' . str_replace('#', '\#', (string) $token[2]) . ')';
        }

        $regex = ltrim($regex, '/');

        if ($regex === '') {
            throw new InvalidArgumentException(sprintf('The front route "%s" is on the root path, which is the front page of the site; give it a path below the root.', $name));
        }

        // WordPress matches the path without its trailing slash, and the
        // entry hands Symfony that path: a route that ends with a slash would
        // never match it.
        if (str_ends_with($route->getPath(), '/')) {
            throw new InvalidArgumentException(sprintf('The front route "%s" ends with a slash; give it a path without one (the rule accepts an optional trailing slash).', $name));
        }

        return '^' . $regex . '/?$';
    }

    private function target(string $name): string
    {
        return 'index.php?' . $this->queryVar . '=' . $name;
    }

    /**
     * Flush the rewrite rules once (soft) when the stored fingerprint of the
     * plugin's rules differs, or when a rule of the plugin is missing from
     * the stored `rewrite_rules`. WordPress defers a flush before
     * `wp_loaded` to that action, so every plugin's rules are in it. With no
     * stored rules (plain permalinks, or rules WordPress will rebuild) only a
     * changed fingerprint flushes. A repair that leaves the stored rules
     * without the plugin's records their hash, and the same stored rules
     * are not repaired again.
     */
    private function flushWhenStale(): void
    {
        $rules = [];

        foreach ($this->rules as $name => $regex) {
            $rules[] = [$regex, $this->target($name)];
        }

        $fingerprint = hash('sha256', (string) json_encode([$this->queryVar, $rules]));
        $stored = get_option('rewrite_rules');
        $recorded = get_option($this->fingerprintOption);
        $current = \is_string($recorded) && ($recorded === $fingerprint || str_starts_with($recorded, $fingerprint . ':'));

        if ($current && !$this->missing($stored)) {
            return;
        }

        // A repair that left the rules without the plugin's (a
        // `rewrite_rules_array` filter strips them) is not repeated until
        // the stored rules change.
        if ($current && $recorded === $fingerprint . ':' . $this->hashOf($stored)) {
            return;
        }

        RewriteSupport::flush(false);
        $after = get_option('rewrite_rules');
        update_option($this->fingerprintOption, $this->missing($after) ? $fingerprint . ':' . $this->hashOf($after) : $fingerprint, true);
    }

    /**
     * Whether stored rules lack a rule of the plugin; no stored rules is
     * not a lack, since WordPress rebuilds them with every rule.
     */
    private function missing(mixed $stored): bool
    {
        if (!\is_array($stored) || $stored === []) {
            return false;
        }

        foreach ($this->rules as $regex) {
            if (!\array_key_exists($regex, $stored)) {
                return true;
            }
        }

        return false;
    }

    private function hashOf(mixed $stored): string
    {
        return hash('sha256', (string) json_encode($stored, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION));
    }
}
