<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use Closure;
use LogicException;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\DependencyInjection\ReservedListenerPriorityPass;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Routing\RedirectingUrlMatcher;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Kernel\Container\EventDispatcherRegistrar;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Http\Routing\WpRouter;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Runtime\WpAccessCheck;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Security\WpCallbackGate;
use Middag\WordPress\Security\WpCapabilityChecker;
use Middag\WordPress\Security\WpNonceVerifier;
use Middag\WordPress\Tests\Runtime\Fixture\AccessPortsKernel;
use Middag\WordPress\Tests\Runtime\Fixture\AlwaysValidCsrfVerifier;
use Middag\WordPress\Tests\Runtime\Fixture\CallbackPass;
use Middag\WordPress\Tests\Runtime\Fixture\ControllerHijackListener;
use Middag\WordPress\Tests\Runtime\Fixture\PluginEventDispatcher;
use Middag\WordPress\Tests\Runtime\Fixture\PluginHttpKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * WP-004 and WP-008: the access gate of a compiled WordPress container decides
 * with the three ports WpBootstrap binds, and a container whose gate lost or
 * replaced any one of them, or its RequireLogin default, fails its boot instead
 * of falling back to a public default with the CSRF step off. The check reads
 * the compiled container after ContainerBuilder::compile(), so no plugin
 * compiler pass, of any type or priority, runs after it; the framework's
 * access listener must decide with that gate.
 *
 * @internal
 */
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
    public function aPluginPassBeforeTheFrameworkAccessConfigurationCannotRemoveTheAuthenticator(): void
    {
        // Priority 5 of TYPE_BEFORE_OPTIMIZATION: after the plugin's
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
    public function aPluginCannotBindAnAlwaysValidCsrfVerifier(): void
    {
        $this->assertTheBootFails(
            static function (ContainerBuilder $builder): void {
                $builder->register(CsrfTokenVerifierInterface::class, AlwaysValidCsrfVerifier::class);
            },
            sprintf('The access gate decides with %s for the access port %s', AlwaysValidCsrfVerifier::class, CsrfTokenVerifierInterface::class),
        );
    }

    #[Test]
    public function aPluginCannotDecorateTheCsrfVerifier(): void
    {
        $this->assertTheBootFails(
            static function (ContainerBuilder $builder): void {
                $builder->register('plugin.csrf', AlwaysValidCsrfVerifier::class)->setDecoratedService(CsrfTokenVerifierInterface::class);
            },
            sprintf('The access gate decides with %s for the access port %s', AlwaysValidCsrfVerifier::class, CsrfTokenVerifierInterface::class),
        );
    }

    #[Test]
    public function aPluginPassAfterTheFrameworkAccessConfigurationCannotMakeTheDefaultPublic(): void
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
    public function aPluginPassLastInBeforeRemovingCannotSwapTheCsrfVerifier(): void
    {
        $this->assertTheBootFails(
            $this->pass(PassConfig::TYPE_BEFORE_REMOVING, \PHP_INT_MIN, static function (ContainerBuilder $container): void {
                self::setGateArgument($container, 'csrf', new Definition(AlwaysValidCsrfVerifier::class));
            }),
            sprintf('The access gate decides with %s for the access port %s', AlwaysValidCsrfVerifier::class, CsrfTokenVerifierInterface::class),
        );
    }

    #[Test]
    public function aPluginRemovePassCannotDropTheAuthenticator(): void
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
    public function aPluginPassAfterRemovingCannotSwapTheCsrfVerifier(): void
    {
        $this->assertTheBootFails(
            $this->pass(PassConfig::TYPE_AFTER_REMOVING, \PHP_INT_MIN, static function (ContainerBuilder $container): void {
                self::setGateArgument($container, 'csrf', new Definition(AlwaysValidCsrfVerifier::class));
            }),
            sprintf('The access gate decides with %s for the access port %s', AlwaysValidCsrfVerifier::class, CsrfTokenVerifierInterface::class),
        );
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotDropTheAuthenticator(): void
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
    public function aPluginPassAfterRemovingCannotMakeTheDefaultPublic(): void
    {
        $this->assertTheBootFails(
            $this->pass(PassConfig::TYPE_AFTER_REMOVING, \PHP_INT_MIN, static function (ContainerBuilder $container): void {
                self::setGateArgument($container, 'default', AccessDefault::Public);
            }),
            'The access default of the access gate must be',
        );
    }

    #[Test]
    public function aPluginPassCannotUnpublishTheGate(): void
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
    public function aPluginPassCannotPointTheListenerAtAnotherGate(): void
    {
        $this->assertTheBootFails(
            $this->pass(PassConfig::TYPE_BEFORE_REMOVING, \PHP_INT_MIN, static function (ContainerBuilder $container): void {
                $container->register('plugin.gate', AccessGate::class)->setArguments([null, null, AccessDefault::Public]);
                $container->getDefinition(WpAccessCheck::LISTENER_ID)->replaceArgument(0, new Reference('plugin.gate'));
            }),
            sprintf('The access listener "%s" must decide with the access gate', WpAccessCheck::LISTENER_ID),
        );
    }

    #[Test]
    public function aPluginPassCannotRemoveTheListener(): void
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
    public function aPluginPassCannotUnregisterTheListener(): void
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
    public function aPluginPassAfterRemovingCannotRemoveTheListener(): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->getDefinition(EventDispatcherRegistrar::SERVICE_ID)->addMethodCall('removeListener', [
                    KernelEvents::CONTROLLER,
                    [new ServiceClosureArgument(new Reference(WpAccessCheck::LISTENER_ID)), '__invoke'],
                ]);
            }),
            sprintf('The event dispatcher "%s" calls removeListener()', EventDispatcherRegistrar::SERVICE_ID),
        );
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotRemoveTheListenerThroughAnAlias(): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->setAlias('plugin.listener', WpAccessCheck::LISTENER_ID);
                $container->getDefinition(EventDispatcherRegistrar::SERVICE_ID)->addMethodCall('removeListener', [
                    KernelEvents::CONTROLLER,
                    [new Reference('plugin.listener'), '__invoke'],
                ]);
            }),
            sprintf('The event dispatcher "%s" calls removeListener()', EventDispatcherRegistrar::SERVICE_ID),
        );
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotRemoveTheListenerAsASubscriber(): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->getDefinition(EventDispatcherRegistrar::SERVICE_ID)->addMethodCall('removeSubscriber', [new Reference(WpAccessCheck::LISTENER_ID)]);
            }),
            sprintf('The event dispatcher "%s" calls removeSubscriber()', EventDispatcherRegistrar::SERVICE_ID),
        );
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotRemoveTheListenerByALowercaseCall(): void
    {
        // PHP method names are case-insensitive: removelistener() runs
        // EventDispatcher::removeListener().
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->getDefinition(EventDispatcherRegistrar::SERVICE_ID)->addMethodCall('removelistener', [
                    KernelEvents::CONTROLLER,
                    [new ServiceClosureArgument(new Reference(WpAccessCheck::LISTENER_ID)), '__invoke'],
                ]);
            }),
            sprintf('The event dispatcher "%s" calls removelistener()', EventDispatcherRegistrar::SERVICE_ID),
        );
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotRemoveTheListenerThroughAFactoryBuiltId(): void
    {
        // Another id whose factory returns the same listener instance: the
        // check refuses every removeListener() whatever it names.
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->register('plugin.same_listener', RouteAccessListener::class)
                    ->setFactory([new Reference('service_container'), 'get'])
                    ->setArguments([WpAccessCheck::LISTENER_ID])
                    ->setPublic(true);
                $container->getDefinition(EventDispatcherRegistrar::SERVICE_ID)->addMethodCall('removeListener', [
                    KernelEvents::CONTROLLER,
                    [new ServiceClosureArgument(new Reference('plugin.same_listener')), '__invoke'],
                ]);
            }),
            sprintf('The event dispatcher "%s" calls removeListener()', EventDispatcherRegistrar::SERVICE_ID),
        );
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotMakeTheEventDispatcherCallAnyOtherMethod(): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->getDefinition(EventDispatcherRegistrar::SERVICE_ID)->addMethodCall('getListeners', [KernelEvents::CONTROLLER]);
            }),
            sprintf('The event dispatcher "%s" calls getListeners()', EventDispatcherRegistrar::SERVICE_ID),
        );
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotAddAListenerInTheReservedRangeByAMixedCaseCall(): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->register('plugin.hijack', ControllerHijackListener::class)->setPublic(true);
                $container->getDefinition(EventDispatcherRegistrar::SERVICE_ID)->addMethodCall('AddListener', [
                    KernelEvents::CONTROLLER,
                    [new ServiceClosureArgument(new Reference('plugin.hijack')), '__invoke'],
                    ReservedListenerPriorityPass::RESERVED_FROM,
                ]);
            }),
            sprintf('runs %s on "kernel.controller" at priority %d', ControllerHijackListener::class, ReservedListenerPriorityPass::RESERVED_FROM),
        );
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotAddASubscriberInTheReservedRangeByALowercaseCall(): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->register('plugin.hijack', ControllerHijackListener::class)->setPublic(true);
                $container->getDefinition(EventDispatcherRegistrar::SERVICE_ID)->addMethodCall('addsubscriber', [new Reference('plugin.hijack')]);
            }),
            sprintf('runs %s on "kernel.controller" at priority 1000', ControllerHijackListener::class),
        );
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotReplaceTheEventDispatcher(): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->getDefinition(EventDispatcherRegistrar::SERVICE_ID)->setClass(PluginEventDispatcher::class);
            }),
            sprintf('The event dispatcher "%s" must be built as %s', EventDispatcherRegistrar::SERVICE_ID, EventDispatcher::class),
        );
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotBuildTheEventDispatcherByAFactory(): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->getDefinition(EventDispatcherRegistrar::SERVICE_ID)->setFactory([PluginEventDispatcher::class, 'create']);
            }),
            sprintf('The event dispatcher "%s" must be built as %s', EventDispatcherRegistrar::SERVICE_ID, EventDispatcher::class),
        );
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotReplaceTheHttpKernel(): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->getDefinition(HttpKernelFactory::KERNEL_ID)->setClass(PluginHttpKernel::class);
            }),
            sprintf('The HTTP kernel "%s" must be built as %s', HttpKernelFactory::KERNEL_ID, HttpKernel::class),
        );
    }

    #[Test]
    #[DataProvider('foreignConfigurators')]
    public function aPluginPassAfterRemovingCannotConfigureTheHttpKernel(mixed $configurator): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container) use ($configurator): void {
                $container->getDefinition(HttpKernelFactory::KERNEL_ID)->setConfigurator($configurator);
            }),
            'with no factory and no configurator but the one of the framework',
        );
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function foreignConfigurators(): iterable
    {
        yield 'a class of the plugin' => [[new Definition(PluginHttpKernel::class), 'handle']];

        yield 'a static method' => [[PluginEventDispatcher::class, 'create']];

        yield 'a function' => ['trim'];

        yield 'a framework class that a factory builds' => [[(new Definition(HttpKernelFactory::class))->setFactory('trim'), 'verify']];
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotGiveTheHttpKernelAnotherDispatcher(): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->register('plugin.dispatcher', EventDispatcher::class)->setPublic(true);
                $container->getDefinition(HttpKernelFactory::KERNEL_ID)->replaceArgument(0, new Reference('plugin.dispatcher'));
            }),
            sprintf('dispatch through the event dispatcher "%s"', EventDispatcherRegistrar::SERVICE_ID),
        );
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotPointTheKernelAliasAtAnotherKernel(): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->register('plugin.kernel', PluginHttpKernel::class)->setPublic(true);
                $container->setAlias(HttpKernelInterface::class, 'plugin.kernel')->setPublic(true);
            }),
            sprintf('The id %s must be an alias of the HTTP kernel "%s"', HttpKernelInterface::class, HttpKernelFactory::KERNEL_ID),
        );
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotReplaceTheKernelAliasByADefinition(): void
    {
        // Code autowired on HttpKernelInterface (AdminRouteRegistrar) would
        // dispatch through the plugin kernel, without the access listener.
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->removeAlias(HttpKernelInterface::class);
                $container->register(HttpKernelInterface::class, PluginHttpKernel::class)->setPublic(true);
            }),
            sprintf('The id %s must be an alias of the HTTP kernel "%s"', HttpKernelInterface::class, HttpKernelFactory::KERNEL_ID),
        );
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotRemoveTheKernelAlias(): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->removeAlias(HttpKernelInterface::class);
            }),
            sprintf('The id %s must be an alias of the HTTP kernel "%s"', HttpKernelInterface::class, HttpKernelFactory::KERNEL_ID),
        );
    }

    #[Test]
    public function theKernelAliasNamesTheHttpKernel(): void
    {
        AccessPortsKernel::init();

        self::assertSame(AccessPortsKernel::get(HttpKernelFactory::KERNEL_ID), AccessPortsKernel::get(HttpKernelInterface::class));
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotAddAListenerInTheReservedRange(): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->register('plugin.hijack', ControllerHijackListener::class)->setPublic(true);
                $container->getDefinition(EventDispatcherRegistrar::SERVICE_ID)->addMethodCall('addListener', [
                    KernelEvents::CONTROLLER,
                    [new ServiceClosureArgument(new Reference('plugin.hijack')), '__invoke'],
                    ReservedListenerPriorityPass::RESERVED_FROM,
                ]);
            }),
            sprintf('runs %s on "kernel.controller" at priority %d', ControllerHijackListener::class, ReservedListenerPriorityPass::RESERVED_FROM),
        );
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotAddASubscriberInTheReservedRange(): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->register('plugin.hijack', ControllerHijackListener::class)->setPublic(true);
                $container->getDefinition(EventDispatcherRegistrar::SERVICE_ID)->addMethodCall('addSubscriber', [new Reference('plugin.hijack')]);
            }),
            sprintf('runs %s on "kernel.controller" at priority 1000', ControllerHijackListener::class),
        );
    }

    /**
     * @param Closure(list<mixed>): array<array-key, mixed> $shape
     */
    #[Test]
    #[DataProvider('unlistedArgumentsProvider')]
    public function aPluginPassAfterRemovingCannotAddAListenerWithUnlistedArguments(Closure $shape): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container) use ($shape): void {
                $container->register('plugin.hijack', ControllerHijackListener::class)->setPublic(true);
                $container->getDefinition(EventDispatcherRegistrar::SERVICE_ID)->addMethodCall('addListener', $shape([
                    KernelEvents::CONTROLLER,
                    [new ServiceClosureArgument(new Reference('plugin.hijack')), '__invoke'],
                    ReservedListenerPriorityPass::RESERVED_FROM,
                ]));
            }),
            'calls addListener() with arguments that are not a list of at most 3 positional values',
        );
    }

    /**
     * Argument shapes the container honours and a positional read misses: a
     * named key, an integer gap, reordered integer keys and one value too many.
     *
     * @return iterable<string, array{Closure(list<mixed>): array<array-key, mixed>}>
     */
    public static function unlistedArgumentsProvider(): iterable
    {
        yield 'named priority' => [static fn (array $arguments): array => [$arguments[0], $arguments[1], 'priority' => $arguments[2]]];

        yield 'integer gap' => [static fn (array $arguments): array => [0 => $arguments[0], 1 => $arguments[1], 7 => $arguments[2]]];

        yield 'reordered keys' => [static fn (array $arguments): array => [1 => $arguments[1], 0 => $arguments[0], 2 => $arguments[2]]];

        yield 'one too many' => [static fn (array $arguments): array => [...$arguments, 0]];
    }

    /**
     * @param array<array-key, mixed> $arguments
     */
    #[Test]
    #[DataProvider('unlistedSubscriberArgumentsProvider')]
    public function aPluginPassAfterRemovingCannotAddASubscriberWithUnlistedArguments(array $arguments): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container) use ($arguments): void {
                $container->register('plugin.hijack', ControllerHijackListener::class)->setPublic(true);
                $container->getDefinition(EventDispatcherRegistrar::SERVICE_ID)->addMethodCall('addSubscriber', $arguments);
            }),
            'calls addSubscriber() with arguments that are not a list of at most 1 positional values',
        );
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>}>
     */
    public static function unlistedSubscriberArgumentsProvider(): iterable
    {
        yield 'named subscriber' => [['subscriber' => new Reference('plugin.hijack')]];

        yield 'integer gap' => [[3 => new Reference('plugin.hijack')]];

        yield 'one too many' => [[new Reference('plugin.hijack'), 0]];
    }

    #[Test]
    public function theAdminEntryDispatchesThroughTheHttpKernelAndDecidesWithTheGate(): void
    {
        AccessPortsKernel::init();

        $registrar = AccessPortsKernel::get(AdminRouteRegistrar::class);
        self::assertInstanceOf(AdminRouteRegistrar::class, $registrar);
        self::assertSame(AccessPortsKernel::get(HttpKernelFactory::KERNEL_ID), (new ReflectionProperty(AdminRouteRegistrar::class, 'kernel'))->getValue($registrar));
        self::assertSame(AccessPortsKernel::get(HttpKernelFactory::ACCESS_GATE_ID), (new ReflectionProperty(AdminRouteRegistrar::class, 'gate'))->getValue($registrar));
        self::assertInstanceOf(RedirectingUrlMatcher::class, (new ReflectionProperty(AdminRouteRegistrar::class, 'matcher'))->getValue($registrar));
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotPointTheAdminEntryAtAnotherMatcher(): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->setDefinition('plugin.matcher', clone $container->getDefinition(HttpKernelFactory::URL_MATCHER_ID));
                $container->getDefinition(AdminRouteRegistrar::class)->replaceArgument(2, new Reference('plugin.matcher'));
            }),
            sprintf('must take the reference "%s" as its $matcher argument', HttpKernelFactory::URL_MATCHER_ID),
        );
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotPointTheAdminEntryAtAnotherKernel(): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->register('plugin.kernel', PluginHttpKernel::class)->setPublic(true);
                $container->getDefinition(AdminRouteRegistrar::class)->replaceArgument(3, new Reference('plugin.kernel'));
            }),
            sprintf('must take the reference "%s" as its $kernel argument', HttpKernelFactory::KERNEL_ID),
        );
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotPointTheRestEntryAtAnotherKernelOrGate(): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->register('plugin.kernel', PluginHttpKernel::class)->setPublic(true);
                $container->getDefinition(WpRestKernel::class)->replaceArgument(0, new Reference('plugin.kernel'));
            }),
            sprintf('The REST entry "%s" must take the reference "%s" as its $kernel argument', WpRestKernel::class, HttpKernelFactory::KERNEL_ID),
        );

        WpKernel::resetAll();

        $this->assertTheBootFails(
            static function (ContainerBuilder $builder): void {
                $builder->register('plugin.gate', AccessGate::class)->setArguments([null, null, AccessDefault::Public]);
                $builder->getDefinition(WpRestKernel::class)->replaceArgument(1, new Reference('plugin.gate'));
            },
            sprintf('must take the reference "%s" as its $gate argument', HttpKernelFactory::ACCESS_GATE_ID),
        );
    }

    #[Test]
    #[DataProvider('restEntryPorts')]
    public function aPluginPassAfterRemovingCannotRepointAPortOfTheRestEntry(int $index, string $argument, ?string $replacement): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container) use ($index, $replacement): void {
                if ($replacement !== null) {
                    $container->setDefinition('plugin.port', clone $container->findDefinition($replacement))->setPublic(true);
                }

                $container->getDefinition(WpRestKernel::class)->replaceArgument($index, $replacement === null ? null : new Reference('plugin.port'));
            }),
            sprintf('as its %s argument', $argument),
        );
    }

    /**
     * @return iterable<string, array{int, string, null|string}>
     */
    public static function restEntryPorts(): iterable
    {
        yield 'reader' => [2, '$reader', HttpKernelFactory::ACCESS_READER_ID];

        yield 'request factory' => [3, '$requests', WpRequestFactory::class];

        yield 'authenticator dropped' => [6, '$authenticator', null];
    }

    #[Test]
    #[DataProvider('frontEntryPorts')]
    public function aPluginPassAfterRemovingCannotRepointAPortOfTheFrontEntry(int $index, string $argument, string $replacement): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container) use ($index, $replacement): void {
                $container->setDefinition('plugin.port', clone $container->findDefinition($replacement))->setPublic(true);
                $container->getDefinition(PublicRouteRegistrar::class)->replaceArgument($index, new Reference('plugin.port'));
            }),
            sprintf('The front entry "%s" must take the reference "%s" as its %s argument', PublicRouteRegistrar::class, $replacement, $argument),
        );
    }

    /**
     * @return iterable<string, array{int, string, string}>
     */
    public static function frontEntryPorts(): iterable
    {
        yield 'router' => [1, '$router', WpRouter::class];

        yield 'kernel' => [2, '$kernel', HttpKernelFactory::KERNEL_ID];

        yield 'reader' => [3, '$reader', HttpKernelFactory::ACCESS_READER_ID];

        yield 'request factory' => [7, '$requests', WpRequestFactory::class];

        yield 'authenticator' => [8, '$authenticator', WpAuthenticator::class];
    }

    #[Test]
    #[DataProvider('callbackGatePorts')]
    public function aPluginPassAfterRemovingCannotRepointAPortOfTheCallbackGate(int $index, string $argument, string $replacement): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container) use ($index, $replacement): void {
                $container->setDefinition('plugin.port', clone $container->findDefinition($replacement))->setPublic(true);
                $container->getDefinition(WpCallbackGate::class)->replaceArgument($index, new Reference('plugin.port'));
            }),
            sprintf('The callback gate "%s" must take the reference "%s" as its %s argument', WpCallbackGate::class, $replacement, $argument),
        );
    }

    /**
     * @return iterable<string, array{int, string, string}>
     */
    public static function callbackGatePorts(): iterable
    {
        yield 'gate' => [0, '$gate', HttpKernelFactory::ACCESS_GATE_ID];

        yield 'reader' => [1, '$reader', HttpKernelFactory::ACCESS_READER_ID];

        yield 'request factory' => [2, '$requests', WpRequestFactory::class];

        yield 'nonce verifier' => [3, '$nonces', CsrfTokenVerifierInterface::class];

        yield 'authenticator' => [5, '$authenticator', WpAuthenticator::class];
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotRepointTheAuthenticatorOfTheAdminEntry(): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->setDefinition('plugin.port', clone $container->findDefinition(WpAuthenticator::class))->setPublic(true);
                $container->getDefinition(AdminRouteRegistrar::class)->replaceArgument(12, new Reference('plugin.port'));
            }),
            sprintf('The admin entry "%s" must take the reference "%s" as its $authenticator argument', AdminRouteRegistrar::class, WpAuthenticator::class),
        );
    }

    #[Test]
    public function aPluginCannotRegisterTheAdminEntryOnAnotherKernel(): void
    {
        // Plugin services() run after the library binding: a definition of
        // its own, wired on another kernel, fails the boot too.
        $this->assertTheBootFails(
            static function (ContainerBuilder $builder): void {
                $builder->register('plugin.kernel', PluginHttpKernel::class);
                $builder->getDefinition(AdminRouteRegistrar::class)->replaceArgument(3, new Reference('plugin.kernel'));
            },
            sprintf('must take the reference "%s" as its $kernel argument', HttpKernelFactory::KERNEL_ID),
        );
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotPointTheAdminEntryAtAnotherGate(): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->setDefinition('plugin.gate', clone $container->getDefinition(HttpKernelFactory::ACCESS_GATE_ID));
                $container->getDefinition(AdminRouteRegistrar::class)->replaceArgument(4, new Reference('plugin.gate'));
            }),
            sprintf('must take the reference "%s" as its $gate argument', HttpKernelFactory::ACCESS_GATE_ID),
        );
    }

    #[Test]
    public function theAdminEntryArgumentsMustBeAPositionalList(): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $definition = $container->getDefinition(AdminRouteRegistrar::class);
                $arguments = $definition->getArguments();
                $arguments[20] = new Reference(HttpKernelFactory::KERNEL_ID);
                $definition->setArguments($arguments);
            }),
            sprintf('The definition of %s passes constructor arguments that are not a list', AdminRouteRegistrar::class),
        );
    }

    #[Test]
    public function aPluginPassAfterRemovingCannotReplaceOrRemoveTheAdminEntry(): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->getDefinition(AdminRouteRegistrar::class)->setFactory([new Reference('plugin.factory'), 'build']);
            }),
            sprintf('The admin entry "%s" must be built as', AdminRouteRegistrar::class),
        );

        WpKernel::resetAll();

        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $container->removeDefinition(AdminRouteRegistrar::class);
            }),
            sprintf('The admin entry "%s" is not a public definition', AdminRouteRegistrar::class),
        );
    }

    #[Test]
    public function theAccessListenerRegisteredByNamedArgumentsFailsTheBoot(): void
    {
        // The framework's own call, rewritten with a named priority, is
        // refused too: the check never guesses what a named key means.
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container): void {
                $dispatcher = $container->getDefinition(EventDispatcherRegistrar::SERVICE_ID);
                $dispatcher->setMethodCalls(array_map(
                    static fn (array $call): array => 'addListener' === $call[0] && KernelEvents::CONTROLLER === $call[1][0]
                        ? [$call[0], ['eventName' => $call[1][0], 'listener' => $call[1][1], 'priority' => $call[1][2] ?? 0]]
                        : $call,
                    $dispatcher->getMethodCalls(),
                ));
            }),
            'with arguments that are not a list',
        );
    }

    /**
     * @param class-string                                  $class
     * @param Closure(list<mixed>): array<array-key, mixed> $shape
     */
    #[Test]
    #[DataProvider('unlistedConstructorArgumentsProvider')]
    public function aPluginPassAfterRemovingCannotRewriteAccessConstructorArgumentsOutOfAList(string $id, string $class, Closure $shape): void
    {
        $this->assertTheBootFails(
            $this->afterRemoving(static function (ContainerBuilder $container) use ($id, $shape): void {
                $definition = $container->getDefinition($id);
                $arguments = $definition->getArguments();
                self::assertTrue(array_is_list($arguments) && \count($arguments) > 1);
                $definition->setArguments($shape($arguments));
            }),
            sprintf('The definition of %s passes constructor arguments that are not a list', $class),
        );
    }

    /**
     * Each constructor the check reads, under each shape the container
     * honours and a positional read misses.
     *
     * @return iterable<string, array{string, class-string, Closure(list<mixed>): array<array-key, mixed>}>
     */
    public static function unlistedConstructorArgumentsProvider(): iterable
    {
        $shapes = [
            'named key' => static fn (array $arguments): array => [...\array_slice($arguments, 0, -1), 'last' => $arguments[\count($arguments) - 1]],
            'integer gap' => static fn (array $arguments): array => [...\array_slice($arguments, 0, -1), 9 => $arguments[\count($arguments) - 1]],
            'reordered keys' => static fn (array $arguments): array => array_reverse($arguments, true),
            'one too many' => static fn (array $arguments): array => [...$arguments, ...array_fill(0, 7, null)],
        ];
        $services = [
            'gate' => [HttpKernelFactory::ACCESS_GATE_ID, AccessGate::class],
            'listener' => [WpAccessCheck::LISTENER_ID, RouteAccessListener::class],
            'kernel' => [HttpKernelFactory::KERNEL_ID, HttpKernel::class],
        ];

        foreach ($services as $service => [$id, $class]) {
            foreach ($shapes as $shape => $reshape) {
                yield $service . ', ' . $shape => [$id, $class, $reshape];
            }
        }
    }

    #[Test]
    public function aPluginListenerBelowTheReservedRangeBoots(): void
    {
        AccessPortsKernel::$change = $this->afterRemoving(static function (ContainerBuilder $container): void {
            $container->register('plugin.late', ControllerHijackListener::class)->setPublic(true);
            $container->getDefinition(EventDispatcherRegistrar::SERVICE_ID)->addMethodCall('addListener', [
                KernelEvents::CONTROLLER,
                [new ServiceClosureArgument(new Reference('plugin.late')), '__invoke'],
                ReservedListenerPriorityPass::RESERVED_FROM - 1,
            ]);
        });
        AccessPortsKernel::init();

        self::assertInstanceOf(RouteAccessListener::class, AccessPortsKernel::get(WpAccessCheck::LISTENER_ID));
    }

    #[Test]
    public function theDispatcherCallsAreReadInAnyLetterCase(): void
    {
        // The same calls under other letter cases run the same methods, so
        // the access listener is still found and the boot passes.
        AccessPortsKernel::$change = $this->afterRemoving(static function (ContainerBuilder $container): void {
            $dispatcher = $container->getDefinition(EventDispatcherRegistrar::SERVICE_ID);
            $dispatcher->setMethodCalls(array_map(
                static fn (array $call): array => [strtoupper((string) $call[0]), $call[1]],
                $dispatcher->getMethodCalls(),
            ));
        });
        AccessPortsKernel::init();

        self::assertInstanceOf(RouteAccessListener::class, AccessPortsKernel::get(WpAccessCheck::LISTENER_ID));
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
     * A plugin compiler pass last in TYPE_AFTER_REMOVING, the last pass type.
     *
     * @param Closure(ContainerBuilder): void $callback
     *
     * @return Closure(ContainerBuilder): void
     */
    private function afterRemoving(Closure $callback): Closure
    {
        return $this->pass(PassConfig::TYPE_AFTER_REMOVING, \PHP_INT_MIN, $callback);
    }

    /**
     * A plugin compiler pass, added from services(), of the given type and priority.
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
