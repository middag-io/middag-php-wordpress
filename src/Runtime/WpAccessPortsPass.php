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
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Security\WpCapabilityChecker;
use Middag\WordPress\Security\WpNonceVerifier;
use ReflectionMethod;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Fails the compile unless the access gate decides with the three WordPress
 * ports under `AccessDefault::RequireLogin` (WP-004, WP-008).
 *
 * The framework's access configuration derives the gate from what is bound:
 * without an authenticator the default becomes `Public` and the CSRF step
 * switches off, and without a capability checker only an action that declares
 * a capability fails the boot. A WordPress container never takes that
 * fallback, and its ports are not replaceable: the gate definition must hold
 * `WpAuthenticator`, `WpCapabilityChecker` and `WpNonceVerifier` (all three
 * `final`, so the class is compared exactly) and the default `RequireLogin`,
 * or the boot fails closed and the plugin stays inert (WP-011).
 *
 * It checks the compiled result, not the bindings: it runs last in
 * `TYPE_BEFORE_REMOVING`, after the framework's access configuration (priority
 * 0 of `TYPE_BEFORE_OPTIMIZATION`), after any product pass of the earlier
 * types and after the optimization passes have resolved aliases, decorators
 * and invalid references, and before the removing passes inline the gate.
 *
 * @internal
 */
final readonly class WpAccessPortsPass implements CompilerPassInterface
{
    /** The lowest priority of `TYPE_BEFORE_REMOVING`, after every product pass of that type. */
    public const int PRIORITY = \PHP_INT_MIN;

    /** The gate's constructor argument, its port and the one class it must build. */
    public const array PORTS = [
        '$authenticator' => [AuthenticatorInterface::class, WpAuthenticator::class],
        '$capabilities' => [CapabilityCheckerInterface::class, WpCapabilityChecker::class],
        '$csrf' => [CsrfTokenVerifierInterface::class, WpNonceVerifier::class],
    ];

    /**
     * @throws LogicException when the gate does not decide with the WordPress ports under RequireLogin
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(HttpKernelFactory::ACCESS_GATE_ID)) {
            throw new LogicException(sprintf('The access gate "%s" is not defined: a WordPress container always decides access with it.', HttpKernelFactory::ACCESS_GATE_ID));
        }

        $gate = $container->getDefinition(HttpKernelFactory::ACCESS_GATE_ID);

        if (AccessGate::class !== $this->classOf($container, $gate)) {
            throw new LogicException(sprintf('The access gate "%s" must be built as %s; a product replaced it.', HttpKernelFactory::ACCESS_GATE_ID, AccessGate::class));
        }

        foreach (self::PORTS as $argument => [$port, $class]) {
            $value = $this->argument($gate, $argument);
            $actual = match (true) {
                $value instanceof Reference && ($container->hasDefinition((string) $value) || $container->hasAlias((string) $value)) => $this->classOf($container, $container->findDefinition((string) $value)),
                $value instanceof Definition => $this->classOf($container, $value),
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

        if (AccessDefault::RequireLogin !== $this->argument($gate, '$default')) {
            throw new LogicException(sprintf('The access default of the access gate must be %s::RequireLogin in a WordPress container.', AccessDefault::class));
        }
    }

    /**
     * The class a definition builds, or null when a factory builds it or it is
     * synthetic: then the class is not known at compile time.
     */
    private function classOf(ContainerBuilder $container, Definition $definition): ?string
    {
        if ($definition->isSynthetic() || null !== $definition->getFactory()) {
            return null;
        }

        $class = $container->getParameterBag()->resolveValue($definition->getClass());

        return \is_string($class) ? ltrim($class, '\\') : null;
    }

    /**
     * A constructor argument of the gate, by name or, once the named arguments
     * are resolved, by position.
     */
    private function argument(Definition $gate, string $name): mixed
    {
        $arguments = $gate->getArguments();

        if (\array_key_exists($name, $arguments)) {
            return $arguments[$name];
        }

        foreach ((new ReflectionMethod(AccessGate::class, '__construct'))->getParameters() as $parameter) {
            if ('$' . $parameter->getName() === $name) {
                return $arguments[$parameter->getPosition()] ?? null;
            }
        }

        return null;
    }
}
