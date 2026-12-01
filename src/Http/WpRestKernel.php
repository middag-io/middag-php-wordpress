<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http;

use LogicException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Middleware;
use Middag\Framework\Http\Auth\CapabilityReference;
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Contract\CapabilityDefinitionInterface;
use Middag\WordPress\Http\Contract\RequestAuthenticatorInterface;
use Middag\WordPress\Http\Contract\RestRouteMiddlewareInterface;
use Middag\WordPress\Http\Response\RestResponse;
use Middag\WordPress\Support\LogSupport;
use Middag\WordPress\Support\UserSupport;
use Psr\Container\ContainerInterface;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use RuntimeException;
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
 *    resolves the controller from the container, injects the method arguments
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
    public function __construct(
        private ContainerInterface $container,
        private RequestAuthenticatorInterface $authenticator,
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
     *    option, else the attribute's `instanceId`. An `instanceid` option
     *    that is not a positive integer, or a negative `instanceId`, is
     *    denied: an explicit but invalid object id never degrades to a check
     *    without one. An `instanceId` of 0 (the default) means "no object":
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
            $auth = $this->authFor($controllerClass, $action);
        } catch (Throwable $throwable) {
            return $this->denyOnFailure($throwable, $controllerClass, $action);
        }

        if (!$auth->login) {
            return true;
        }

        $user = $this->authenticator->resolveUser($request);

        if ($user instanceof WP_Error) {
            return $user;
        }

        if (!$user instanceof WP_User || $user->ID <= 0) {
            return new WP_Error('unauthorized', 'User not authenticated.', ['status' => 401]);
        }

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
        $controller = ControllerResolver::resolve($this->container, $controllerClass);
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
     * is fetched from the container, falling back to a zero-argument `new`
     * when unregistered, and must implement {@see RestRouteMiddlewareInterface}.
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
        $this->refuseInterfaceAttribute($controllerClass, $action, Middleware::class);

        $attributes = [];

        foreach ($this->classChain($controllerClass) as $class) {
            array_push($attributes, ...$this->traitAttributes($class, Middleware::class), ...$class->getAttributes(Middleware::class));
        }

        foreach ($this->methodDeclarations($controllerClass, $action) as $declaration) {
            array_push($attributes, ...$declaration->getAttributes(Middleware::class));
        }

        if ($attributes === []) {
            return [];
        }

        $resolved = [];
        $seen = [];

        foreach ($attributes as $attribute) {
            // Only an identical declaration (same arguments) is a duplicate: a
            // different one for the same class still runs, so no gate is dropped.
            $key = serialize($attribute->getArguments());

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            foreach ($attribute->newInstance()->middleware as $id) {
                $instance = $this->container->has($id)
                    ? $this->container->get($id)
                    : (class_exists($id) ? new $id() : null);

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
            LogSupport::resolve($this->container, 'wordpress', 'http')->error(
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
     */
    private function userMeets(WP_User $user, CapabilityRequirement $requirement, int $instanceId): bool
    {
        $capability = $this->capabilityOf($requirement);
        $objectId = $this->objectIdOf($requirement, $instanceId);

        if ($capability === null || $objectId === null) {
            return false;
        }

        return $objectId > 0
            ? UserSupport::userCan($user, $capability, $objectId)
            : UserSupport::userCan($user, $capability);
    }

    /**
     * The meta-capability object id of a requirement: its `instanceid` option
     * when set, else the attribute's `instanceId`. Zero means "no object".
     * Null means an explicit but invalid id (an option that is not a positive
     * integer, or a negative attribute id), which the caller denies.
     */
    private function objectIdOf(CapabilityRequirement $requirement, int $instanceId): ?int
    {
        if (!isset($requirement->options['instanceid'])) {
            return $instanceId >= 0 ? $instanceId : null;
        }

        $option = $requirement->options['instanceid'];

        if (!is_int($option) && !is_string($option)) {
            return null;
        }

        $objectId = filter_var($option, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($objectId) ? $objectId : null;
    }

    /**
     * The WordPress capability a requirement stands for: its reference key,
     * else the reference of its definition object, else the reference of its
     * definition class, built from the container (or with a zero-argument `new`
     * when not registered). Null when none of them yields a non-empty key.
     */
    private function capabilityOf(CapabilityRequirement $requirement): ?string
    {
        $capability = $requirement->key()
            ?? ($requirement->definition ?? $this->buildDefinition($requirement->definitionClass))?->capabilityReference()->key;

        return $capability !== null && $capability !== '' ? $capability : null;
    }

    private function buildDefinition(?string $definitionClass): ?CapabilityDefinitionInterface
    {
        if ($definitionClass === null || !is_a($definitionClass, CapabilityDefinitionInterface::class, true)) {
            return null;
        }

        try {
            $definition = $this->container->has($definitionClass)
                ? $this->container->get($definitionClass)
                : $this->instantiateWithoutArguments($definitionClass);
        } catch (Throwable) {
            return null;
        }

        return $definition instanceof CapabilityDefinitionInterface ? $definition : null;
    }

    /**
     * @param class-string<CapabilityDefinitionInterface> $class
     */
    private function instantiateWithoutArguments(string $class): ?object
    {
        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();

        if (!$reflection->isInstantiable() || ($constructor instanceof ReflectionMethod && $constructor->getNumberOfRequiredParameters() > 0)) {
            return null;
        }

        return $reflection->newInstance();
    }

    /**
     * The traits a class uses, including the traits those traits use.
     *
     * @param ReflectionClass<object> $class
     *
     * @return list<ReflectionClass<object>>
     */
    private function traitsOf(ReflectionClass $class): array
    {
        $traits = [];

        foreach ($class->getTraits() as $trait) {
            $traits[] = $trait;
            array_push($traits, ...$this->traitsOf($trait));
        }

        return $traits;
    }

    /**
     * The controller's class hierarchy, the root ancestor first and the
     * concrete class last.
     *
     * @param class-string $controllerClass
     *
     * @return list<ReflectionClass<object>>
     */
    private function classChain(string $controllerClass): array
    {
        $chain = [];

        for ($class = new ReflectionClass($controllerClass); $class instanceof ReflectionClass; $class = $class->getParentClass()) {
            array_unshift($chain, $class);
        }

        return $chain;
    }

    /**
     * Every declaration of the action method on the controller's path, the
     * root-most first and the executed method last: for each class from the
     * root ancestor down, the method of each of its traits (nested traits
     * included, and a trait method aliased to the action name) then the
     * method the class itself declares; finally the executed method.
     *
     * @param class-string $controllerClass
     *
     * @return list<ReflectionMethod>
     */
    private function methodDeclarations(string $controllerClass, string $action): array
    {
        $declarations = [];

        foreach ($this->classChain($controllerClass) as $class) {
            foreach ([...$this->traitsOf($class), $class] as $holder) {
                if ($holder !== $class && $holder->hasMethod($action)) {
                    $declarations[] = $holder->getMethod($action);
                }

                foreach ($holder->getTraitAliases() as $alias => $original) {
                    if ($alias === $action && str_contains($original, '::')) {
                        [$trait, $name] = explode('::', $original, 2);

                        if (trait_exists($trait) && method_exists($trait, $name)) {
                            $declarations[] = new ReflectionMethod($trait, $name);
                        }
                    }
                }
            }

            if ($class->hasMethod($action) && $class->getMethod($action)->getDeclaringClass()->getName() === $class->getName()) {
                $declarations[] = $class->getMethod($action);
            }
        }

        $declarations[] = new ReflectionMethod($controllerClass, $action);

        return $declarations;
    }

    /**
     * Refuses an attribute (`#[Auth]` or `#[Middleware]`) declared on an
     * interface the controller implements, on the interface itself or on the
     * action method: an interface cannot carry the guard of its
     * implementations, and ignoring it would fail open.
     *
     * @param class-string         $controllerClass
     * @param class-string<object> $attribute
     *
     * @throws LogicException
     */
    private function refuseInterfaceAttribute(string $controllerClass, string $action, string $attribute): void
    {
        foreach ((new ReflectionClass($controllerClass))->getInterfaces() as $interface) {
            $declared = $interface->getAttributes($attribute) !== []
                || ($interface->hasMethod($action) && $interface->getMethod($action)->getAttributes($attribute) !== []);

            if ($declared) {
                throw new LogicException(sprintf('#[%s] on interface %s is not supported: declare it on the controller, its parent classes or their traits.', (new ReflectionClass($attribute))->getShortName(), $interface->getName()));
            }
        }
    }

    /**
     * The effective `#[Auth]` for an action: every declaration on the path is
     * merged, and a stricter one is never weakened by a nearer one.
     *
     * Collected: the executed method and the same method on every ancestor and
     * trait (aliases included), the concrete class, every ancestor, and the
     * traits of all of them, nested traits included.
     *
     * - An opt-out (`login: false`) counts only when it is declared in the body
     *   of the concrete class itself, on the class or on a method it declares;
     *   there the method wins over the class. Anywhere else it is ignored.
     * - Otherwise the protective declarations merge: login is required, the
     *   capabilities and requirements are the union of all of them, and every
     *   other field (context, instance id) comes from the nearest one, a
     *   method before a class and a child before a parent.
     * - With no protective declaration the default is "login required".
     *
     * An `#[Auth]` on an implemented interface is refused.
     *
     * @throws LogicException when an implemented interface declares #[Auth]
     */
    private function authFor(string $controllerClass, string $action): Auth
    {
        $this->refuseInterfaceAttribute($controllerClass, $action, Auth::class);

        $concrete = new ReflectionClass($controllerClass);
        $executed = new ReflectionMethod($controllerClass, $action);

        $bodyAttributes = $this->declaredInClassBody($executed, $concrete)
            ? $executed->getAttributes(Auth::class)
            : [];

        if ($bodyAttributes === []) {
            $bodyAttributes = $concrete->getAttributes(Auth::class);
        }

        if ($bodyAttributes !== [] && !$bodyAttributes[0]->newInstance()->login) {
            return $bodyAttributes[0]->newInstance();
        }

        $attributes = [];

        foreach (array_reverse($this->methodDeclarations($controllerClass, $action)) as $declaration) {
            array_push($attributes, ...$declaration->getAttributes(Auth::class));
        }

        foreach (array_reverse($this->classChain($controllerClass)) as $class) {
            array_push($attributes, ...$class->getAttributes(Auth::class), ...$this->traitAttributes($class, Auth::class));
        }

        $protective = [];

        foreach ($attributes as $attribute) {
            $auth = $attribute->newInstance();

            if ($auth->login) {
                $protective[] = $auth;
            }
        }

        if ($protective === []) {
            return new Auth();
        }

        $requirements = [];

        foreach ($protective as $auth) {
            foreach ($auth->requirements as $requirement) {
                if (!in_array($requirement, $requirements, false)) {
                    $requirements[] = $requirement;
                }
            }
        }

        return new Auth(true, [], $protective[0]->context, $protective[0]->instanceId, $requirements);
    }

    /**
     * Whether a method is written in the body of the class itself, not
     * imported from a trait or inherited (a trait method keeps the trait's
     * source lines).
     *
     * @param ReflectionClass<object> $class
     */
    private function declaredInClassBody(ReflectionMethod $method, ReflectionClass $class): bool
    {
        $start = $method->getStartLine();

        return $method->getDeclaringClass()->getName() === $class->getName()
            && $method->getFileName() === $class->getFileName()
            && $start !== false
            && $start >= (int) $class->getStartLine()
            && $start <= (int) $class->getEndLine();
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

        foreach ($this->traitsOf($class) as $trait) {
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
