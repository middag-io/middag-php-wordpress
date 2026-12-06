<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use Closure;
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
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Runtime\WpAccessCheck;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Security\WpCapabilityChecker;
use Middag\WordPress\Security\WpNonceVerifier;
use Middag\WordPress\Tests\Runtime\Fixture\AccessPortsKernel;
use Middag\WordPress\Tests\Runtime\Fixture\AlwaysValidCsrfVerifier;
use Middag\WordPress\Tests\Runtime\Fixture\CallbackPass;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * WP-004 and WP-008: the access gate of a compiled WordPress container decides
 * with the three ports WpBootstrap binds, and a container whose gate lost or
 * replaced any one of them, or its RequireLogin default, fails its boot instead
 * of falling back to a public default with the CSRF step off. The check reads
 * the compiled container after ContainerBuilder::compile(), so no product
 * compiler pass, of any type or priority, runs after it; the framework's
 * access listener must decide with that gate.
 *
 * @internal
 */
#[CoversClass(WpBootstrap::class)]
#[CoversClass(WpAccessCheck::class)]
#[CoversClass(WpKernel::class)]
final class WpBootstrapAccessCompositionTest extends TestCase
{
    protected function setUp(): void
    {
        WpKernel::resetAll();
        AccessPortsKernel::$change = null;
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        AccessPortsKernel::$change = null;
    }

    #[Test]
    public function theCompiledGateDecidesWithTheThreeWordPressPorts(): void
    {
        AccessPortsKernel::init();

        $gate = AccessPortsKernel::get(HttpKernelFactory::ACCESS_GATE_ID);

        self::assertInstanceOf(AccessGate::class, $gate);
        self::assertInstanceOf(WpAuthenticator::class, $this->property($gate, 'authenticator'));
        self::assertInstanceOf(WpCapabilityChecker::class, $this->property($gate, 'capabilities'));
        self::assertInstanceOf(WpNonceVerifier::class, $this->property($gate, 'csrf'));
        self::assertSame(AccessDefault::RequireLogin, $this->property($gate, 'default'));
        self::assertTrue($gate->hasAuthenticator());
        self::assertTrue($gate->appliesCsrf());
    }

    #[Test]
    public function withoutTheAuthenticatorTheBootFails(): void
    {
        $this->assertTheBootFails($this->unbind(AuthenticatorInterface::class), $this->rejected(AuthenticatorInterface::class));
    }

    #[Test]
    public function withoutTheCapabilityCheckerTheBootFails(): void
    {
        $this->assertTheBootFails($this->unbind(CapabilityCheckerInterface::class), $this->rejected(CapabilityCheckerInterface::class));
    }

    #[Test]
    public function withoutTheCsrfVerifierTheBootFails(): void
    {
        // The framework's access configuration refuses it first: the CSRF
        // step applies and no verifier is bound.
        $this->assertTheBootFails($this->unbind(CsrfTokenVerifierInterface::class), sprintf('no %s is bound', CsrfTokenVerifierInterface::class));
    }

    #[Test]
    public function aProductPassBeforeTheFrameworkAccessConfigurationCannotRemoveTheAuthenticator(): void
    {
        // Priority 5 of TYPE_BEFORE_OPTIMIZATION: after the product's
        // services(), before the framework pass at priority 0, which would
        // then derive a Public default and switch the CSRF step off.
        $this->assertTheBootFails(
            static function (ContainerBuilder $builder): void {
                $builder->addCompilerPass(new CallbackPass(static function (ContainerBuilder $container): void {
                    $container->removeAlias(AuthenticatorInterface::class);
                }), PassConfig::TYPE_BEFORE_OPTIMIZATION, 5);
            },
            $this->rejected(AuthenticatorInterface::class),
        );
    }

    #[Test]
    public function aProductCannotBindAnAlwaysValidCsrfVerifier(): void
    {
        $this->assertTheBootFails(
            static function (ContainerBuilder $builder): void {
                $builder->register(CsrfTokenVerifierInterface::class, AlwaysValidCsrfVerifier::class);
            },
            sprintf('The access gate decides with %s for the access port %s', AlwaysValidCsrfVerifier::class, CsrfTokenVerifierInterface::class),
        );
    }

    #[Test]
    public function aProductCannotDecorateTheCsrfVerifier(): void
    {
        $this->assertTheBootFails(
            static function (ContainerBuilder $builder): void {
                $builder->register('product.csrf', AlwaysValidCsrfVerifier::class)->setDecoratedService(CsrfTokenVerifierInterface::class);
            },
            sprintf('The access gate decides with %s for the access port %s', AlwaysValidCsrfVerifier::class, CsrfTokenVerifierInterface::class),
        );
    }

    #[Test]
    public function aProductPassAfterTheFrameworkAccessConfigurationCannotMakeTheDefaultPublic(): void
    {
        $this->assertTheBootFails(
            static function (ContainerBuilder $builder): void {
                $builder->addCompilerPass(new CallbackPass(static function (ContainerBuilder $container): void {
                    $container->getDefinition(HttpKernelFactory::ACCESS_GATE_ID)->setArgument('$default', AccessDefault::Public);
                }), PassConfig::TYPE_BEFORE_OPTIMIZATION, -5);
            },
            'The access default of the access gate must be',
        );
    }

    #[Test]
    public function aProductPassLastInBeforeRemovingCannotSwapTheCsrfVerifier(): void
    {
        $this->assertTheBootFails(
            $this->pass(PassConfig::TYPE_BEFORE_REMOVING, \PHP_INT_MIN, static function (ContainerBuilder $container): void {
                self::setGateArgument($container, 'csrf', new Definition(AlwaysValidCsrfVerifier::class));
            }),
            sprintf('The access gate decides with %s for the access port %s', AlwaysValidCsrfVerifier::class, CsrfTokenVerifierInterface::class),
        );
    }

    #[Test]
    public function aProductRemovePassCannotDropTheAuthenticator(): void
    {
        $this->assertTheBootFails(
            $this->pass(PassConfig::TYPE_REMOVE, \PHP_INT_MIN, static function (ContainerBuilder $container): void {
                self::setGateArgument($container, 'authenticator', null);
                self::setGateArgument($container, 'default', AccessDefault::Public);
                self::setGateArgument($container, 'csrf', null);
            }),
            $this->rejected(AuthenticatorInterface::class),
        );
    }

    #[Test]
    public function aProductPassAfterRemovingCannotSwapTheCsrfVerifier(): void
    {
        $this->assertTheBootFails(
            $this->pass(PassConfig::TYPE_AFTER_REMOVING, \PHP_INT_MIN, static function (ContainerBuilder $container): void {
                self::setGateArgument($container, 'csrf', new Definition(AlwaysValidCsrfVerifier::class));
            }),
            sprintf('The access gate decides with %s for the access port %s', AlwaysValidCsrfVerifier::class, CsrfTokenVerifierInterface::class),
        );
    }

    #[Test]
    public function aProductPassAfterRemovingCannotDropTheAuthenticator(): void
    {
        $this->assertTheBootFails(
            $this->pass(PassConfig::TYPE_AFTER_REMOVING, \PHP_INT_MIN, static function (ContainerBuilder $container): void {
                self::setGateArgument($container, 'authenticator', null);
                self::setGateArgument($container, 'default', AccessDefault::Public);
            }),
            $this->rejected(AuthenticatorInterface::class),
        );
    }

    #[Test]
    public function aProductPassAfterRemovingCannotMakeTheDefaultPublic(): void
    {
        $this->assertTheBootFails(
            $this->pass(PassConfig::TYPE_AFTER_REMOVING, \PHP_INT_MIN, static function (ContainerBuilder $container): void {
                self::setGateArgument($container, 'default', AccessDefault::Public);
            }),
            'The access default of the access gate must be',
        );
    }

    #[Test]
    public function aProductPassCannotUnpublishTheGate(): void
    {
        // After the visibility pass: the private gate is inlined into the
        // listener and its definition removed.
        $this->assertTheBootFails(
            $this->pass(PassConfig::TYPE_BEFORE_OPTIMIZATION, HostVisibilityPass::PRIORITY - 1, static function (ContainerBuilder $container): void {
                $container->getDefinition(HttpKernelFactory::ACCESS_GATE_ID)->setPublic(false);
            }),
            sprintf('The access gate "%s" is not a public definition', HttpKernelFactory::ACCESS_GATE_ID),
        );
    }

    #[Test]
    public function aProductPassCannotPointTheListenerAtAnotherGate(): void
    {
        $this->assertTheBootFails(
            $this->pass(PassConfig::TYPE_BEFORE_REMOVING, \PHP_INT_MIN, static function (ContainerBuilder $container): void {
                $container->register('product.gate', AccessGate::class)->setArguments([null, null, AccessDefault::Public]);
                $container->getDefinition(WpAccessCheck::LISTENER_ID)->replaceArgument(0, new Reference('product.gate'));
            }),
            sprintf('The access listener "%s" must decide with the access gate', WpAccessCheck::LISTENER_ID),
        );
    }

    #[Test]
    public function aProductPassCannotRemoveTheListener(): void
    {
        $this->assertTheBootFails(
            $this->pass(PassConfig::TYPE_AFTER_REMOVING, \PHP_INT_MIN, static function (ContainerBuilder $container): void {
                $container->removeDefinition(WpAccessCheck::LISTENER_ID);
                $dispatcher = $container->getDefinition(EventDispatcherRegistrar::SERVICE_ID);
                $dispatcher->setMethodCalls(array_values(array_filter(
                    $dispatcher->getMethodCalls(),
                    static fn (array $call): bool => !str_contains(serialize($call[1]), WpAccessCheck::LISTENER_ID),
                )));
            }),
            sprintf('The access listener "%s" is not a public definition', WpAccessCheck::LISTENER_ID),
        );
    }

    #[Test]
    public function aProductPassCannotUnregisterTheListener(): void
    {
        // Before RegisterListenersPass: the listener stays defined but is
        // never added to the event dispatcher.
        $this->assertTheBootFails(
            $this->pass(PassConfig::TYPE_BEFORE_OPTIMIZATION, -100, static function (ContainerBuilder $container): void {
                $container->getDefinition(WpAccessCheck::LISTENER_ID)->clearTag('kernel.event_listener');
            }),
            sprintf('The access listener "%s" must listen to "kernel.controller" at priority 128', WpAccessCheck::LISTENER_ID),
        );
    }

    #[Test]
    public function theAccessListenerIsTheFrameworksOnTheCompiledGate(): void
    {
        AccessPortsKernel::init();

        $listener = AccessPortsKernel::get(WpAccessCheck::LISTENER_ID);

        self::assertInstanceOf(RouteAccessListener::class, $listener);
        self::assertSame(AccessPortsKernel::get(HttpKernelFactory::ACCESS_GATE_ID), (new ReflectionProperty(RouteAccessListener::class, 'gate'))->getValue($listener));
    }

    /**
     * A product compiler pass, added from services(), of the given type and priority.
     *
     * @param Closure(ContainerBuilder): void $callback
     *
     * @return Closure(ContainerBuilder): void
     */
    private function pass(string $type, int $priority, Closure $callback): Closure
    {
        return static function (ContainerBuilder $builder) use ($type, $priority, $callback): void {
            $builder->addCompilerPass(new CallbackPass($callback), $type, $priority);
        };
    }

    /**
     * Set a gate argument after the named arguments became positional.
     */
    private static function setGateArgument(ContainerBuilder $container, string $name, mixed $value): void
    {
        foreach ((new ReflectionMethod(AccessGate::class, '__construct'))->getParameters() as $parameter) {
            if ($parameter->getName() === $name) {
                $container->getDefinition(HttpKernelFactory::ACCESS_GATE_ID)->setArgument($parameter->getPosition(), $value);

                return;
            }
        }

        self::fail(sprintf('AccessGate has no argument $%s.', $name));
    }

    /**
     * @return Closure(ContainerBuilder): void
     */
    private function unbind(string $port): Closure
    {
        return static function (ContainerBuilder $builder) use ($port): void {
            if ($builder->hasAlias($port)) {
                $builder->removeAlias($port);
            }

            $builder->removeDefinition($port);
        };
    }

    private function rejected(string $port): string
    {
        return sprintf('The access gate decides with nothing for the access port %s', $port);
    }

    /**
     * @param Closure(ContainerBuilder): void $change
     */
    private function assertTheBootFails(Closure $change, string $message): void
    {
        AccessPortsKernel::$change = $change;
        AccessPortsKernel::init();

        try {
            AccessPortsKernel::container();
            self::fail('The changed access composition must fail the boot.');
        } catch (KernelBootException $kernelBootException) {
            $cause = $kernelBootException->getPrevious();
            self::assertInstanceOf(LogicException::class, $cause);
            self::assertStringContainsString($message, $cause->getMessage());
        }
    }

    private function property(AccessGate $gate, string $name): mixed
    {
        return (new ReflectionProperty(AccessGate::class, $name))->getValue($gate);
    }
}
