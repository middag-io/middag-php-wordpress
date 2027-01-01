<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Runtime;

use LogicException;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\DependencyInjection\ReservedListenerPriorityPass;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\StartErrors;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Http\Routing\WpRouter;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Security\WpCallbackGate;
use Middag\WordPress\Security\WpCapabilityChecker;
use Middag\WordPress\Security\WpNonceVerifier;
use ReflectionMethod;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Fails the boot unless the compiled container decides access with the three
 * WordPress ports under `AccessDefault::RequireLogin` (WP-004, WP-008).
 *
 * The framework's access configuration derives the gate from what is bound:
 * without an authenticator the default becomes `Public` and the CSRF step
 * switches off, and without a capability checker only an action that declares
 * a capability fails the boot. A WordPress container never takes that
 * fallback, and its ports are not replaceable: the gate must hold
 * `WpAuthenticator`, `WpCapabilityChecker` and `WpNonceVerifier` (all three
 * `final`, so the class is compared exactly) and the default `RequireLogin`,
 * and the framework's `RouteAccessListener` must decide with that gate on the
 * event and at the priority it declares, on Symfony's `EventDispatcher` that
 * Symfony's `HttpKernel` dispatches through and `HttpKernelInterface` aliases,
 * with no dispatcher call other than `addListener()` and `addSubscriber()` in
 * any letter case, each with its arguments a positional list, and no plugin
 * listener in the framework's reserved range of `kernel.controller`, or the
 * boot fails closed and the plugin stays inert (WP-011). The constructor
 * arguments it reads must be a positional list too: the container honours
 * named keys, integer gaps and reordered keys that a positional read misses.
 *
 * Threat model: plugin code is trusted. The check guards the access wiring
 * against misconfiguration and accidental third-party compiler passes, not
 * against a hostile plugin, which can bypass the gate in plain PHP anyway.
 * It covers the gate's ports and default, the listener's gate, event, method
 * and priority, the dispatcher's class, calls and argument shape, the kernel's
 * class, dispatcher and interface alias, and the reserved range, whose
 * `Middag\Framework\` exemption mirrors the framework's
 * `ReservedListenerPriorityPass` (WP-008, rule 3), and the admin entry, whose
 * matcher, kernel and gate arguments must be the kernel's URL matcher,
 * `http_kernel` and the access gate.
 *
 * It runs on the compiled container, after `ContainerBuilder::compile()`
 * returned, so no compiler pass of any type or priority runs after it.
 * `publish()` tags the gate, the listener, the kernel and the dispatcher as
 * host entries before the compile: all four stay public definitions, never
 * inlined or removed, so the check reads them by id. A pass that unpublishes,
 * removes or inlines any of them fails the boot too. A dumped container is
 * written only after this check passed, and the warm boot loads that verified
 * dump.
 *
 * @internal
 */
final readonly class WpAccessCheck
{
    /** The listener that runs the gate on every routed request. */
    public const string LISTENER_ID = 'middag.listener.route_access';

    /** The event, method and priority the listener runs on (WP-008, rule 1). */
    public const array LISTENER_CALL = [KernelEvents::CONTROLLER, '__invoke', 128];

    /** The gate's constructor argument, its port and the one class it must build. */
    public const array PORTS = [
        '$authenticator' => [AuthenticatorInterface::class, WpAuthenticator::class],
        '$capabilities' => [CapabilityCheckerInterface::class, WpCapabilityChecker::class],
        '$csrf' => [CsrfTokenVerifierInterface::class, WpNonceVerifier::class],
    ];

    /** The only method calls the event dispatcher may receive, lowercased. */
    private const array DISPATCHER_CALLS = ['addlistener', 'addsubscriber'];

    /** The namespace of the framework's own listeners, as its reserved priority pass reads it. */
    private const string FRAMEWORK_NAMESPACE = 'Middag\Framework\\';

    /**
     * Tag the gate, the listener, the kernel and the dispatcher as host
     * entries, so the compile keeps them as public definitions the check can
     * read. Called after the HTTP kernel services are registered and before
     * the compile.
     */
    public static function publish(ContainerBuilder $builder): void
    {
        foreach ([HttpKernelFactory::ACCESS_GATE_ID, self::LISTENER_ID, HttpKernelFactory::KERNEL_ID, EventDispatcherRegistrar::SERVICE_ID] as $id) {
            if ($builder->hasDefinition($id) && !$builder->getDefinition($id)->hasTag(HostVisibilityPass::HOST_ENTRY_TAG)) {
                $builder->getDefinition($id)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
            }
        }
    }

    /**
     * @throws LogicException when the compiled container does not decide access with the WordPress ports under RequireLogin
     */
    public static function verify(ContainerBuilder $container): void
    {
        if (!$container->isCompiled()) {
            throw new LogicException('The WordPress access check reads a compiled container only.');
        }

        // Each check runs, and what is wrong is told at once.
        $errors = new StartErrors();

        foreach ([self::verifyGate(...), self::verifyListener(...), self::verifyAdminEntry(...), self::verifyRestEntry(...), self::verifyFrontEntry(...), self::verifyCallbackGate(...)] as $check) {
            $errors->attempt(static fn () => $check($container));
        }

        $errors->stop();
    }

    private static function verifyGate(ContainerBuilder $container): void
    {
        $gate = self::publicDefinition($container, HttpKernelFactory::ACCESS_GATE_ID, 'access gate');

        if (AccessGate::class !== self::classOf($container, $gate)) {
            throw new LogicException(sprintf('The access gate "%s" must be built as %s; a plugin replaced it.', HttpKernelFactory::ACCESS_GATE_ID, AccessGate::class));
        }

        foreach (self::PORTS as $argument => [$port, $class]) {
            $value = self::argument(AccessGate::class, $gate, $argument);
            $actual = match (true) {
                $value instanceof Reference && ($container->hasDefinition((string) $value) || $container->hasAlias((string) $value)) => self::classOf($container, $container->findDefinition((string) $value)),
                $value instanceof Definition => self::classOf($container, $value),
                default => null,
            };

            if ($class !== $actual) {
                throw new LogicException(sprintf(
                    'The access gate decides with %s for the access port %s, and a WordPress container accepts only %s: it never lets the gate fall back to a public default, switch the CSRF step off or take another port. Keep the binding of WpBootstrap::configure().',
                    $actual ?? 'nothing',
                    $port,
                    $class,
                ));
            }
        }

        if (AccessDefault::RequireLogin !== self::argument(AccessGate::class, $gate, '$default')) {
            throw new LogicException(sprintf('The access default of the access gate must be %s::RequireLogin in a WordPress container.', AccessDefault::class));
        }
    }

    /**
     * The admin entry the library registers matches with the kernel's URL
     * matcher, dispatches through the checked kernel and decides with the
     * checked gate: its `$matcher` argument is the reference
     * `middag.url_matcher`, its `$kernel` argument the reference
     * `http_kernel` and its `$gate` argument the reference to the access gate, read by position under the same list-shape rule as the
     * kernel's `$dispatcher` (WP-008, rule 3). It is built exactly as
     * {@see AdminRouteRegistrar}, with no factory and no configurator.
     */
    private static function verifyAdminEntry(ContainerBuilder $container): void
    {
        $registrar = self::publicDefinition($container, AdminRouteRegistrar::class, 'admin entry');

        if (AdminRouteRegistrar::class !== self::classOf($container, $registrar) || null !== $registrar->getConfigurator()) {
            throw new LogicException(sprintf('The admin entry "%s" must be built as %s, with no factory and no configurator; a plugin replaced it.', AdminRouteRegistrar::class, AdminRouteRegistrar::class));
        }

        foreach (['$matcher' => HttpKernelFactory::URL_MATCHER_ID, '$kernel' => HttpKernelFactory::KERNEL_ID, '$gate' => HttpKernelFactory::ACCESS_GATE_ID, '$authenticator' => WpAuthenticator::class] as $argument => $id) {
            $value = self::argument(AdminRouteRegistrar::class, $registrar, $argument);

            if (!$value instanceof Reference || $id !== (string) $value) {
                throw new LogicException(sprintf('The admin entry "%s" must take the reference "%s" as its %s argument; a plugin pointed it at %s.', AdminRouteRegistrar::class, $id, $argument, $value instanceof Reference ? '"' . $value . '"' : get_debug_type($value)));
            }
        }
    }

    /**
     * The REST entry is built by the library on `http_kernel` and the access
     * gate, as the admin entry is (WP-008, rule 16): its permission callback
     * decides with the checked gate and its callback dispatches through the
     * kernel the access listener guards.
     */
    private static function verifyRestEntry(ContainerBuilder $container): void
    {
        $kernel = self::publicDefinition($container, WpRestKernel::class, 'REST entry');

        if (WpRestKernel::class !== self::classOf($container, $kernel) || null !== $kernel->getConfigurator()) {
            throw new LogicException(sprintf('The REST entry "%s" must be built as %s, with no factory and no configurator; a plugin replaced it.', WpRestKernel::class, WpRestKernel::class));
        }

        // The reader decides what each route requires, the factory builds the
        // request the gate decides on, and the authenticator refuses an unknown
        // host error before the gate: each is the library's own.
        $ports = [
            '$kernel' => HttpKernelFactory::KERNEL_ID,
            '$gate' => HttpKernelFactory::ACCESS_GATE_ID,
            '$reader' => HttpKernelFactory::ACCESS_READER_ID,
            '$requests' => WpRequestFactory::class,
            '$authenticator' => WpAuthenticator::class,
        ];

        foreach ($ports as $argument => $id) {
            $value = self::argument(WpRestKernel::class, $kernel, $argument);

            if (!$value instanceof Reference || $id !== (string) $value) {
                throw new LogicException(sprintf('The REST entry "%s" must take the reference "%s" as its %s argument; a plugin pointed it at %s.', WpRestKernel::class, $id, $argument, $value instanceof Reference ? '"' . $value . '"' : get_debug_type($value)));
            }
        }
    }

    /**
     * The front entry is built by the library on `http_kernel`, whose access
     * listener decides a front route with the checked gate (WP-008, rule 22),
     * with the library's requirement reader and request factory.
     */
    private static function verifyFrontEntry(ContainerBuilder $container): void
    {
        $registrar = self::publicDefinition($container, PublicRouteRegistrar::class, 'front entry');

        if (PublicRouteRegistrar::class !== self::classOf($container, $registrar) || null !== $registrar->getConfigurator()) {
            throw new LogicException(sprintf('The front entry "%s" must be built as %s, with no factory and no configurator; a plugin replaced it.', PublicRouteRegistrar::class, PublicRouteRegistrar::class));
        }

        $ports = [
            '$router' => WpRouter::class,
            '$kernel' => HttpKernelFactory::KERNEL_ID,
            '$reader' => HttpKernelFactory::ACCESS_READER_ID,
            '$requests' => WpRequestFactory::class,
            '$authenticator' => WpAuthenticator::class,
        ];

        foreach ($ports as $argument => $id) {
            $value = self::argument(PublicRouteRegistrar::class, $registrar, $argument);

            if (!$value instanceof Reference || $id !== (string) $value) {
                throw new LogicException(sprintf('The front entry "%s" must take the reference "%s" as its %s argument; a plugin pointed it at %s.', PublicRouteRegistrar::class, $id, $argument, $value instanceof Reference ? '"' . $value . '"' : get_debug_type($value)));
            }
        }
    }

    /**
     * The gate of the callbacks outside the kernel decides with the checked
     * gate, the library's reader and request factory, the checked CSRF
     * verifier and the authenticator (WP-008, rule 25).
     */
    private static function verifyCallbackGate(ContainerBuilder $container): void
    {
        $gate = self::publicDefinition($container, WpCallbackGate::class, 'callback gate');

        if (WpCallbackGate::class !== self::classOf($container, $gate) || null !== $gate->getConfigurator()) {
            throw new LogicException(sprintf('The callback gate "%s" must be built as %s, with no factory and no configurator; a plugin replaced it.', WpCallbackGate::class, WpCallbackGate::class));
        }

        $ports = [
            '$gate' => HttpKernelFactory::ACCESS_GATE_ID,
            '$reader' => HttpKernelFactory::ACCESS_READER_ID,
            '$requests' => WpRequestFactory::class,
            '$nonces' => CsrfTokenVerifierInterface::class,
            '$authenticator' => WpAuthenticator::class,
        ];

        foreach ($ports as $argument => $id) {
            $value = self::argument(WpCallbackGate::class, $gate, $argument);

            if (!$value instanceof Reference || $id !== (string) $value) {
                throw new LogicException(sprintf('The callback gate "%s" must take the reference "%s" as its %s argument; a plugin pointed it at %s.', WpCallbackGate::class, $id, $argument, $value instanceof Reference ? '"' . $value . '"' : get_debug_type($value)));
            }
        }
    }

    /**
     * The listener is the framework's, decides with the checked gate and is
     * registered on the event dispatcher where the framework declares it; the
     * dispatcher is Symfony's, the kernel is Symfony's and dispatches through
     * it, the dispatcher receives only registering calls and no plugin
     * listener runs before it.
     */
    private static function verifyListener(ContainerBuilder $container): void
    {
        $listener = self::publicDefinition($container, self::LISTENER_ID, 'access listener');

        if (RouteAccessListener::class !== self::classOf($container, $listener)) {
            throw new LogicException(sprintf('The access listener "%s" must be built as %s; a plugin replaced it.', self::LISTENER_ID, RouteAccessListener::class));
        }

        $gate = self::argument(RouteAccessListener::class, $listener, '$gate');

        if (!$gate instanceof Reference || HttpKernelFactory::ACCESS_GATE_ID !== (string) $gate) {
            throw new LogicException(sprintf('The access listener "%s" must decide with the access gate "%s"; a plugin pointed it at another gate.', self::LISTENER_ID, HttpKernelFactory::ACCESS_GATE_ID));
        }

        $dispatcher = self::publicDefinition($container, EventDispatcherRegistrar::SERVICE_ID, 'event dispatcher');

        if (EventDispatcher::class !== self::classOf($container, $dispatcher) || null !== $dispatcher->getConfigurator()) {
            throw new LogicException(sprintf('The event dispatcher "%s" must be built as %s, with no factory and no configurator; a plugin replaced it.', EventDispatcherRegistrar::SERVICE_ID, EventDispatcher::class));
        }

        self::verifyKernel($container);

        foreach ($dispatcher->getMethodCalls() as [$call, $arguments]) {
            // PHP method names are case-insensitive, so the name is compared
            // lowercased, and only the two registering calls are allowed: any
            // other call, removeListener() or removeSubscriber() included,
            // could detach the listener through an id that builds the same
            // instance.
            $name = strtolower((string) $call);

            if (!\in_array($name, self::DISPATCHER_CALLS, true)) {
                throw new LogicException(sprintf('The event dispatcher "%s" calls %s(), and a WordPress container lets it call only addListener() and addSubscriber(): another call could detach the access listener "%s".', EventDispatcherRegistrar::SERVICE_ID, $call, self::LISTENER_ID));
            }

            // The check reads the arguments by position, and the container
            // honours named keys and sparse or reordered integer keys: a call
            // whose arguments are not a plain list could move a listener past
            // the check, so it is refused.
            $most = self::DISPATCHER_CALLS[0] === $name ? 3 : 1;

            if (!array_is_list($arguments) || \count($arguments) > $most) {
                throw new LogicException(sprintf('The event dispatcher "%s" calls %s() with arguments that are not a list of at most %d positional values, and a WordPress container reads them only by position: named or out-of-order arguments could register a listener before the access listener "%s".', EventDispatcherRegistrar::SERVICE_ID, $call, $most, self::LISTENER_ID));
            }

            self::verifyReservedPriority($container, $name, $arguments);
        }

        [$event, $method, $priority] = self::LISTENER_CALL;

        if (!self::listens($dispatcher, $event, $method, $priority)) {
            throw new LogicException(sprintf('The access listener "%s" must listen to "%s" at priority %d on the event dispatcher "%s"; a plugin unregistered or moved it.', self::LISTENER_ID, $event, $priority, EventDispatcherRegistrar::SERVICE_ID));
        }
    }

    /**
     * The kernel is Symfony's `HttpKernel`, built by its class, and dispatches
     * through the checked event dispatcher; its interface id is an alias that
     * names it, never a definition of its own or missing, so code autowired
     * on the interface dispatches through the access listener. The framework
     * hangs one configurator on it outside production, its check of the
     * capabilities the routes require; any other one is refused.
     */
    private static function verifyKernel(ContainerBuilder $container): void
    {
        $kernel = self::publicDefinition($container, HttpKernelFactory::KERNEL_ID, 'HTTP kernel');
        $dispatcher = HttpKernel::class === self::classOf($container, $kernel) && self::isConfiguredOnlyByTheFramework($container, $kernel)
            ? self::argument(HttpKernel::class, $kernel, '$dispatcher')
            : null;

        if (!$dispatcher instanceof Reference || EventDispatcherRegistrar::SERVICE_ID !== (string) $dispatcher) {
            throw new LogicException(sprintf('The HTTP kernel "%s" must be built as %s, with no factory and no configurator but the one of the framework, and dispatch through the event dispatcher "%s"; a plugin replaced it.', HttpKernelFactory::KERNEL_ID, HttpKernel::class, EventDispatcherRegistrar::SERVICE_ID));
        }

        if (!$container->hasAlias(HttpKernelInterface::class) || HttpKernelFactory::KERNEL_ID !== (string) $container->getAlias(HttpKernelInterface::class)) {
            throw new LogicException(sprintf('The id %s must be an alias of the HTTP kernel "%s"; a plugin removed it, pointed it at another kernel or registered another service under it.', HttpKernelInterface::class, HttpKernelFactory::KERNEL_ID));
        }
    }

    private static function isConfiguredOnlyByTheFramework(ContainerBuilder $container, Definition $kernel): bool
    {
        $configurator = $kernel->getConfigurator();

        if ($configurator === null) {
            return true;
        }

        $check = \is_array($configurator) ? ($configurator[0] ?? null) : null;

        return $check instanceof Definition
            && null === $check->getConfigurator()
            && str_starts_with((string) self::classOf($container, $check), self::FRAMEWORK_NAMESPACE);
    }

    /**
     * No listener outside the framework runs on `kernel.controller` at or
     * above the framework's reserved floor, where it could run before the
     * access listener or stop the event: the framework's own pass guards it
     * in `TYPE_BEFORE_REMOVING`, and a later pass could add one.
     *
     * @param list<mixed> $arguments
     */
    private static function verifyReservedPriority(ContainerBuilder $container, string $call, array $arguments): void
    {
        $listeners = match ($call) {
            'addlistener' => [[$arguments[0] ?? null, $arguments[2] ?? 0, self::serviceClass($container, $arguments[1] ?? null)]],
            'addsubscriber' => self::subscriptions(self::serviceClass($container, $arguments[0] ?? null)),
            default => [],
        };

        foreach ($listeners as [$event, $priority, $class]) {
            if (!\in_array($event, [KernelEvents::CONTROLLER, ControllerEvent::class], true)
                || (\is_int($priority) && $priority < ReservedListenerPriorityPass::RESERVED_FROM)
                || (null !== $class && str_starts_with($class, self::FRAMEWORK_NAMESPACE))) {
                continue;
            }

            throw new LogicException(sprintf('The event dispatcher "%s" runs %s on "%s" at priority %s, and priority %d and above on that event is reserved for the framework: a plugin listener there could run before the access listener "%s".', EventDispatcherRegistrar::SERVICE_ID, $class ?? 'a listener of no known class', KernelEvents::CONTROLLER, \is_int($priority) ? (string) $priority : get_debug_type($priority), ReservedListenerPriorityPass::RESERVED_FROM, self::LISTENER_ID));
        }
    }

    /**
     * The events a subscriber class subscribes to, with priority, or one
     * unknown entry when the class is not a known subscriber.
     *
     * @return list<array{mixed, mixed, ?string}>
     */
    private static function subscriptions(?string $class): array
    {
        if (null === $class || !is_subclass_of($class, EventSubscriberInterface::class)) {
            return [[KernelEvents::CONTROLLER, null, $class]];
        }

        $subscriptions = [];

        foreach ($class::getSubscribedEvents() as $event => $params) {
            $entries = \is_array($params) && \is_array($params[0] ?? null) ? $params : [\is_array($params) ? $params : [$params]];

            foreach ($entries as $entry) {
                $subscriptions[] = [$event, \is_array($entry) ? ($entry[1] ?? 0) : 0, $class];
            }
        }

        return $subscriptions;
    }

    /**
     * The class of the service a listener callable or a subscriber names, or
     * null when it names no service or its class is not known.
     */
    private static function serviceClass(ContainerBuilder $container, mixed $target): ?string
    {
        $target = \is_array($target) ? ($target[0] ?? null) : $target;

        if ($target instanceof ServiceClosureArgument) {
            $target = $target->getValues()[0] ?? null;
        }

        if ($target instanceof Reference && ($container->hasDefinition((string) $target) || $container->hasAlias((string) $target))) {
            $target = $container->findDefinition((string) $target);
        }

        return $target instanceof Definition ? self::classOf($container, $target) : null;
    }

    private static function listens(Definition $dispatcher, string $event, string $method, int $priority): bool
    {
        foreach ($dispatcher->getMethodCalls() as [$call, $arguments]) {
            $callable = $arguments[1] ?? null;

            if ('addlistener' === strtolower((string) $call)
                && $event === ($arguments[0] ?? null)
                && $priority === ($arguments[2] ?? 0)
                && \is_array($callable)
                && $method === ($callable[1] ?? null)
                && ($callable[0] ?? null) instanceof ServiceClosureArgument
                && self::LISTENER_ID === (string) ($callable[0]->getValues()[0] ?? '')) {
                return true;
            }
        }

        return false;
    }

    private static function publicDefinition(ContainerBuilder $container, string $id, string $role): Definition
    {
        if (!$container->hasDefinition($id) || !$container->getDefinition($id)->isPublic()) {
            throw new LogicException(sprintf('The %s "%s" is not a public definition of the compiled container: a WordPress container always decides access with it, and a plugin removed, inlined or unpublished it.', $role, $id));
        }

        return $container->getDefinition($id);
    }

    /**
     * The class a definition builds, or null when a factory builds it or it is
     * synthetic: then the class is not known at compile time.
     */
    private static function classOf(ContainerBuilder $container, Definition $definition): ?string
    {
        if ($definition->isSynthetic() || null !== $definition->getFactory()) {
            return null;
        }

        $class = $container->getParameterBag()->resolveValue($definition->getClass());

        return \is_string($class) ? ltrim($class, '\\') : null;
    }

    /**
     * A constructor argument, by position. The compile resolves named
     * arguments to positions; a definition whose arguments are still named,
     * sparse, reordered or more than the constructor takes is refused, since
     * the container would honour a shape the check does not read.
     *
     * @param class-string $class
     */
    private static function argument(string $class, Definition $definition, string $name): mixed
    {
        $arguments = $definition->getArguments();
        $parameters = (new ReflectionMethod($class, '__construct'))->getParameters();

        if (!array_is_list($arguments) || \count($arguments) > \count($parameters)) {
            throw new LogicException(sprintf('The definition of %s passes constructor arguments that are not a list of at most %d positional values, and a WordPress container reads them only by position: a plugin rewrote the access wiring.', $class, \count($parameters)));
        }

        foreach ($parameters as $parameter) {
            if ('$' . $parameter->getName() === $name) {
                return $arguments[$parameter->getPosition()] ?? null;
            }
        }

        return null;
    }
}
