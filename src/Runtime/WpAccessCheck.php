<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Runtime;

use LogicException;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Security\WpCapabilityChecker;
use Middag\WordPress\Security\WpNonceVerifier;
use ReflectionMethod;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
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
 * event and at the priority it declares, or the boot fails closed and the
 * plugin stays inert (WP-011).
 *
 * It runs on the compiled container, after `ContainerBuilder::compile()`
 * returned, so no compiler pass of any type or priority runs after it.
 * `publish()` tags the gate and the listener as host entries before the
 * compile: both stay public definitions, never inlined or removed, so the
 * check reads them by id. A pass that unpublishes, removes or inlines either
 * fails the boot too. A dumped container is written only after this check
 * passed, and the warm boot loads that verified dump.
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

    /**
     * Tag the gate and the listener as host entries, so the compile keeps both
     * as public definitions the check can read. Called after the HTTP kernel
     * services are registered and before the compile.
     */
    public static function publish(ContainerBuilder $builder): void
    {
        foreach ([HttpKernelFactory::ACCESS_GATE_ID, self::LISTENER_ID] as $id) {
            if ($builder->hasDefinition($id)) {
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

        $gate = self::publicDefinition($container, HttpKernelFactory::ACCESS_GATE_ID, 'access gate');

        if (AccessGate::class !== self::classOf($container, $gate)) {
            throw new LogicException(sprintf('The access gate "%s" must be built as %s; a product replaced it.', HttpKernelFactory::ACCESS_GATE_ID, AccessGate::class));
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

        self::verifyListener($container);
    }

    /**
     * The listener is the framework's, decides with the checked gate and is
     * registered on the event dispatcher where the framework declares it.
     */
    private static function verifyListener(ContainerBuilder $container): void
    {
        $listener = self::publicDefinition($container, self::LISTENER_ID, 'access listener');

        if (RouteAccessListener::class !== self::classOf($container, $listener)) {
            throw new LogicException(sprintf('The access listener "%s" must be built as %s; a product replaced it.', self::LISTENER_ID, RouteAccessListener::class));
        }

        $gate = self::argument(RouteAccessListener::class, $listener, '$gate');

        if (!$gate instanceof Reference || HttpKernelFactory::ACCESS_GATE_ID !== (string) $gate) {
            throw new LogicException(sprintf('The access listener "%s" must decide with the access gate "%s"; a product pointed it at another gate.', self::LISTENER_ID, HttpKernelFactory::ACCESS_GATE_ID));
        }

        $dispatcher = $container->hasDefinition(EventDispatcherRegistrar::SERVICE_ID) ? $container->getDefinition(EventDispatcherRegistrar::SERVICE_ID) : null;

        [$event, $method, $priority] = self::LISTENER_CALL;

        if (!$dispatcher instanceof Definition || !self::listens($dispatcher, $event, $method, $priority)) {
            throw new LogicException(sprintf('The access listener "%s" must listen to "%s" at priority %d on the event dispatcher "%s"; a product unregistered or moved it.', self::LISTENER_ID, $event, $priority, EventDispatcherRegistrar::SERVICE_ID));
        }
    }

    private static function listens(Definition $dispatcher, string $event, string $method, int $priority): bool
    {
        foreach ($dispatcher->getMethodCalls() as [$call, $arguments]) {
            $callable = $arguments[1] ?? null;

            if ('addListener' === $call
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
            throw new LogicException(sprintf('The %s "%s" is not a public definition of the compiled container: a WordPress container always decides access with it, and a product removed, inlined or unpublished it.', $role, $id));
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
     * A constructor argument, by name or, once the named arguments are
     * resolved, by position.
     *
     * @param class-string $class
     */
    private static function argument(string $class, Definition $definition, string $name): mixed
    {
        $arguments = $definition->getArguments();

        if (\array_key_exists($name, $arguments)) {
            return $arguments[$name];
        }

        foreach ((new ReflectionMethod($class, '__construct'))->getParameters() as $parameter) {
            if ('$' . $parameter->getName() === $name) {
                return $arguments[$parameter->getPosition()] ?? null;
            }
        }

        return null;
    }
}
