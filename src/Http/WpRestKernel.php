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
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Middleware;
use Middag\Framework\Http\Auth\CapabilityReference;
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\WordPress\Http\Contract\RequestAuthenticatorInterface;
use Middag\WordPress\Http\Contract\RestRouteMiddlewareInterface;
use Middag\WordPress\Http\Response\RestResponse;
use Middag\WordPress\Support\UserSupport;
use Psr\Log\LoggerInterface;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_User;

/**
 * Dispatch kernel for attribute-routed WordPress REST controllers.
 *
 * The counterpart of the admin {@see WpHttpKernel} for the REST surface. WP
 * splits a route into a `permission_callback` (a boolean gate) and a `callback`
 * (the handler); this kernel supplies both from the controller's PHP 8
 * attributes:
 *
 *  - {@see authorize()} reads `#[Auth]` (method wins over class; absent = login
 *    required, a secure default), resolves the user through the injected
 *    {@see RequestAuthenticatorInterface} (the session/token seam the
 *    imperative controllers use) and requires every capability the attribute
 *    lists of that user, with `user_can()`.
 *  - {@see handle()} composes the route-middleware chain declared with
 *    `#[Middleware]` (an authorization or rate-limit gate) around the action,
 *    reads the controller from the controller locator, injects the method arguments
 *    (the request plus named path parameters) and returns its
 *    {@see WP_REST_Response}, preserving the controller's response envelope.
 *
 * Route middleware speaks {@see RestRouteMiddlewareInterface} (WP-REST-native),
 * not the framework's HttpFoundation contract, so a denial stays inside the REST
 * envelope; a controller wiring an entry that does not implement it fails loud at
 * dispatch (a wiring bug, not a request error).
 *
 * @api
 */
final readonly class WpRestKernel
{
    /**
     * @param ServiceLocator<mixed> $controllers the framework's `middag.controller_locator`
     * @param ServiceLocator<mixed> $middleware  the framework's `middag.route_middleware_locator`
     */
    public function __construct(
        private RequestAuthenticatorInterface $authenticator,
        #[Autowire(service: 'middag.controller_locator')]
        private ServiceLocator $controllers,
        #[Autowire(service: 'middag.route_middleware_locator')]
        private ServiceLocator $middleware,
        private CapabilityDefinitionLocator $capabilityDefinitions,
        private LoggerInterface $logger,
    ) {}

    /**
     * Permission callback: enforce the route's `#[Auth]` requirement.
     *
     * 1. `OPTIONS` (CORS preflight) passes.
     * 2. `login: false` passes.
     * 3. The authenticator resolves the user: a `WP_Error` is returned as is,
     *    no user, or a user with an ID that is not positive (WordPress's
     *    logged-out user is ID 0), gives `401 unauthorized`.
     * 4. Every requirement of the attribute (its `capabilities` and its
     *    `requirements`) must pass `user_can()` for the resolved user, or the
     *    result is `403 forbidden`. The resolved user may be a token user, so
     *    the check never reads the session user (`current_user_can()`).
     *    A requirement whose capability cannot be resolved is denied, never
     *    skipped. An attribute with no capability means login only.
     * 5. The object id of a meta capability is the requirement's `instanceid`
     *    option, else the `instanceid` of its definition's options, else the
     *    attribute's `instanceId`. An `instanceid` option that is not a
     *    non-negative integer (null, a negative, a float, a non-numeric
     *    string), or a negative `instanceId`, is denied: an explicit but
     *    invalid object id never degrades to a check without one. An
     *    `instanceid` option or an `instanceId` of 0 (the default) means
     *    "no object":
     *    the capability is checked as a primitive one, and core meta
     *    capabilities (`edit_post` and the like) then map to `do_not_allow`
     *    in `map_meta_cap()`, so they are denied.
     * 6. A `Throwable` while the attribute or a capability is resolved, or
     *    while `user_can()` runs, is logged and denied with `403 forbidden`;
     *    it never leaves the permission callback as a 500.
     *
     * The `host` of a {@see CapabilityReference} is not read: the framework
     * defines no host convention, so the key goes to `user_can()` whatever the
     * host says. A key no role holds is denied;
     * a multisite super admin passes any key except `do_not_allow`, which
     * grants nothing a super admin does not already hold.
     */
    public function authorize(string $controllerClass, string $action, WP_REST_Request $request): true|WP_Error
    {
        if ($request->get_method() === 'OPTIONS') {
            return true;
        }

        try {
            $auths = $this->authsFor($controllerClass, $action);
        } catch (Throwable $throwable) {
            return $this->denyOnFailure($throwable, $controllerClass, $action);
        }

        if (!$auths[0]->login) {
            return true;
        }

        $user = $this->authenticator->resolveUser($request);

        if ($user instanceof WP_Error) {
            return $user;
        }

        if (!$user instanceof WP_User || $user->ID <= 0) {
            return new WP_Error('unauthorized', 'User not authenticated.', ['status' => 401]);
        }

        foreach ($auths as $auth) {
            foreach ($auth->requirements as $requirement) {
                try {
                    $isMet = $this->userMeets($user, $requirement, $auth->instanceId);
                } catch (Throwable $throwable) {
                    return $this->denyOnFailure($throwable, $controllerClass, $action);
                }

                if (!$isMet) {
                    return $this->forbidden();
                }
            }
        }

        return true;
    }

    /**
     * Route callback: run the `#[Middleware]` chain around the action.
     *
     * The chain is resolved before the try/catch so a middleware that violates
     * {@see RestRouteMiddlewareInterface} fails loud (a wiring bug surfaced at
     * dispatch, mirroring how the framework kernel treats route middleware). Any
     * throw from the chain or the action is caught and enveloped as a 500, so a
     * request-time failure never breaks the REST response envelope.
     */
    public function handle(string $controllerClass, string $action, WP_REST_Request $request): WP_REST_Response
    {
        $middlewares = $this->resolveRouteMiddleware($controllerClass, $action);

        try {
            $pipeline = fn (WP_REST_Request $request): WP_REST_Response => $this->invokeAction($controllerClass, $action, $request);

            return $this->runRouteMiddleware($middlewares, $request, $pipeline);
        } catch (Throwable) {
            return RestResponse::internalError();
        }
    }

    /**
     * Resolve the controller, invoke the action and envelope its result — the
     * innermost link the middleware chain wraps.
     */
    private function invokeAction(string $controllerClass, string $action, WP_REST_Request $request): WP_REST_Response
    {
        $controller = $this->controllers->get($controllerClass);

        if (!\is_object($controller)) {
            throw new LogicException(sprintf('The controller "%s" is not an object.', $controllerClass));
        }

        $reflection = new ReflectionMethod($controllerClass, $action);

        /** @var mixed $result */
        $result = $reflection->invokeArgs($controller, $this->resolveArguments($reflection, $request));

        return $result instanceof WP_REST_Response ? $result : RestResponse::success($result);
    }

    /**
     * Resolve the ordered route-middleware chain declared via `#[Middleware]`.
     *
     * Declarations accumulate, they never replace one another. Outermost
     * first: for each class from the root ancestor down to the concrete
     * class, the middleware of its traits and then its own; then the
     * method-level middleware of each declaration of the action method, from
     * the root-most declaring ancestor down to the executed method. Each entry
     * is read from the route middleware locator (a service tagged
     * `middag.route_middleware`; an id the locator does not hold throws) and
     * must implement {@see RestRouteMiddlewareInterface}.
     * A `#[Middleware]` on an implemented interface is refused.
     *
     * @param class-string $controllerClass
     *
     * @return list<RestRouteMiddlewareInterface>
     *
     * @throws LogicException when an implemented interface declares #[Middleware]
     */
    private function resolveRouteMiddleware(string $controllerClass, string $action): array
    {
        ControllerDeclarations::refuseInterfaceAttribute($controllerClass, $action, Middleware::class);

        $attributes = [];

        foreach (ControllerDeclarations::classChain($controllerClass) as $class) {
            array_push($attributes, ...$this->traitAttributes($class, Middleware::class), ...$class->getAttributes(Middleware::class));
        }

        foreach (ControllerDeclarations::methodDeclarations($controllerClass, $action) as $declaration) {
            array_push($attributes, ...$declaration->getAttributes(Middleware::class));
        }

        if ($attributes === []) {
            return [];
        }

        $resolved = [];
        $seen = [];

        foreach ($attributes as $attribute) {
            foreach ($attribute->newInstance()->middleware as $id) {
                // A middleware id runs once: the first (outermost) occurrence wins.
                if (isset($seen[$id])) {
                    continue;
                }

                $seen[$id] = true;

                $instance = $this->middleware->get($id);

                if (!$instance instanceof RestRouteMiddlewareInterface) {
                    throw new RuntimeException(sprintf(
                        'REST route middleware "%s" must implement %s.',
                        $id,
                        RestRouteMiddlewareInterface::class,
                    ));
                }

                $resolved[] = $instance;
            }
        }

        return $resolved;
    }

    /**
     * Compose the route-middleware chain around the action, outermost first.
     *
     * @param list<RestRouteMiddlewareInterface>          $middlewares
     * @param callable(WP_REST_Request): WP_REST_Response $action
     */
    private function runRouteMiddleware(array $middlewares, WP_REST_Request $request, callable $action): WP_REST_Response
    {
        $next = $action;

        foreach (array_reverse($middlewares) as $middleware) {
            $current = $next;
            $next = static fn (WP_REST_Request $request): WP_REST_Response => $middleware->process($request, $current);
        }

        return $next($request);
    }

    private function forbidden(): WP_Error
    {
        return new WP_Error('forbidden', 'Access denied.', ['status' => 403]);
    }

    /**
     * Deny a request whose authorization subject could not be resolved, and
     * log why. Fails closed: the throw becomes a 403, never a 500. A logger
     * that throws in turn is ignored, so logging cannot reopen the 500.
     */
    private function denyOnFailure(Throwable $throwable, string $controllerClass, string $action): WP_Error
    {
        try {
            $this->logger->error(
                'REST authorization failed while resolving the route requirements; the request is denied.',
                ['exception' => $throwable, 'controller' => $controllerClass, 'action' => $action],
            );
        } catch (Throwable) {
            // The request is already denied; a broken logger must not turn the denial into a 500.
        }

        return $this->forbidden();
    }

    /**
     * Whether the user holds the capability a requirement stands for, with the
     * meta-capability object id when there is one. Fails closed: a requirement
     * with no resolvable capability, or with an invalid object id, is not met.
     *
     * The object id comes from the requirement's `instanceid` option, else its
     * definition's, else the declaration's `instanceId`
     * ({@see RequirementResolver::objectIdOf()}). This kernel reads #[Auth]
     * itself, without the framework join, so a requirement carries no
     * declaration scope here: the declaration it came from is `$instanceId`.
     */
    private function userMeets(WP_User $user, CapabilityRequirement $requirement, int $instanceId): bool
    {
        $definition = RequirementResolver::definitionOf($requirement, $this->capabilityDefinitions);
        $capability = RequirementResolver::capabilityOf($requirement, $definition);
        $objectId = RequirementResolver::objectIdOf($requirement, $definition, $instanceId);

        if ($capability === null || $objectId === null) {
            return false;
        }

        return $objectId > 0
            ? UserSupport::userCan($user, $capability, $objectId)
            : UserSupport::userCan($user, $capability);
    }

    /**
     * The `#[Auth]` declarations that apply to an action; every protective one
     * must pass, each with its own `instanceId`, and a stricter declaration is
     * never weakened by a nearer one.
     *
     * Collected: the executed method and the same method on every ancestor and
     * trait (aliases included), the concrete class, every ancestor, and the
     * traits of all of them, nested traits included.
     *
     * - An opt-out (`login: false`) is honoured only in the body of the
     *   concrete class: on a method the class itself declares (not one it
     *   inherits or imports from a trait), which then decides alone; or on the
     *   class itself, and then only when no protective method-level
     *   declaration exists on the path. Anywhere else it is ignored.
     * - Otherwise the protective declarations apply together: method level
     *   first, then class level, the nearest first.
     * - With no protective declaration the default is "login required".
     *
     * An `#[Auth]` on an implemented interface is refused.
     *
     * @return non-empty-list<Auth> a single `login: false` entry means public
     *
     * @throws LogicException when an implemented interface declares #[Auth]
     */
    private function authsFor(string $controllerClass, string $action): array
    {
        ControllerDeclarations::refuseInterfaceAttribute($controllerClass, $action, Auth::class);

        $executed = new ReflectionMethod($controllerClass, $action);

        if (ControllerMethodOrigin::isDeclaredInBody($controllerClass, $action)) {
            $own = $executed->getAttributes(Auth::class);

            if ($own !== [] && !$own[0]->newInstance()->login) {
                return [$own[0]->newInstance()];
            }
        }

        $methodLevel = [];

        foreach (array_reverse(ControllerDeclarations::methodDeclarations($controllerClass, $action)) as $declaration) {
            array_push($methodLevel, ...$this->protectiveOf($declaration->getAttributes(Auth::class)));
        }

        $concrete = (new ReflectionClass($controllerClass))->getAttributes(Auth::class);

        if ($methodLevel === [] && $concrete !== [] && !$concrete[0]->newInstance()->login) {
            return [$concrete[0]->newInstance()];
        }

        $classLevel = [];

        foreach (array_reverse(ControllerDeclarations::classChain($controllerClass)) as $class) {
            array_push($classLevel, ...$this->protectiveOf([...$class->getAttributes(Auth::class), ...$this->traitAttributes($class, Auth::class)]));
        }

        $auths = [];

        foreach ([...$methodLevel, ...$classLevel] as $auth) {
            // The executed method is also one of its own prototypes: an
            // identical declaration is checked once.
            if (!in_array($auth, $auths, false)) {
                $auths[] = $auth;
            }
        }

        return $auths === [] ? [new Auth()] : $auths;
    }

    /**
     * @param list<ReflectionAttribute<Auth>> $attributes
     *
     * @return list<Auth>
     */
    private function protectiveOf(array $attributes): array
    {
        $protective = [];

        foreach ($attributes as $attribute) {
            $auth = $attribute->newInstance();

            if ($auth->login) {
                $protective[] = $auth;
            }
        }

        return $protective;
    }

    /**
     * The class-level attributes declared on the traits of a class.
     *
     * @template T of object
     *
     * @param ReflectionClass<object> $class
     * @param class-string<T>         $attribute
     *
     * @return list<ReflectionAttribute<T>>
     */
    private function traitAttributes(ReflectionClass $class, string $attribute): array
    {
        $attributes = [];

        foreach (ControllerDeclarations::traitsOf($class) as $trait) {
            array_push($attributes, ...$trait->getAttributes($attribute));
        }

        return $attributes;
    }

    /**
     * Resolve an action's arguments: the request object by type, otherwise the
     * matching request parameter by name (falling back to the declared default).
     *
     * @return list<mixed>
     */
    private function resolveArguments(ReflectionMethod $reflection, WP_REST_Request $request): array
    {
        $arguments = [];

        foreach ($reflection->getParameters() as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && $type->getName() === WP_REST_Request::class) {
                $arguments[] = $request;

                continue;
            }

            $value = $request->get_param($parameter->getName());

            if ($value === null && $parameter->isDefaultValueAvailable()) {
                $arguments[] = $parameter->getDefaultValue();

                continue;
            }

            $arguments[] = $value;
        }

        return $arguments;
    }
}
