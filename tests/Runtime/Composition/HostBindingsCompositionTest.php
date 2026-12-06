<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Composition;

use Middag\Framework\Http\EventListener\ControllerResultListener;
use Middag\Framework\Http\Inertia\InertiaConfiguration;
use Middag\Framework\Http\Inertia\InertiaRequestListener;
use Middag\Framework\Observability\NullErrorReporter;
use Middag\WordPress\Bus\WpUserContext;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\HostBindingsKernel;
use Middag\WordPress\Tests\Runtime\Fixture\HostBindingsProbe;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * WP-006 rules 1 and 10, WP-011 "Inertia has one writer": in the compiled
 * container of a product, the WordPress bindings win over the framework's
 * null defaults of the same ports, the class C error reporter is the
 * framework default, and the Inertia request listener the WordPress adapter
 * needs is registered and carries the product's configuration.
 *
 * @internal
 */
#[CoversClass(WpKernel::class)]
#[CoversClass(WpBootstrap::class)]
final class HostBindingsCompositionTest extends TestCase
{
    protected function setUp(): void
    {
        WpKernel::resetAll();
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
    }

    #[Test]
    public function theUserContextIsTheWordPressOneNotTheNullDefault(): void
    {
        self::assertInstanceOf(WpUserContext::class, $this->probe()->userContext);
    }

    #[Test]
    public function theErrorReporterIsTheFrameworkDefaultOfAClassCPort(): void
    {
        self::assertInstanceOf(NullErrorReporter::class, $this->probe()->errorReporter);
    }

    #[Test]
    public function theInertiaListenerIsRegisteredWithTheProductConfigurationAndSubscribed(): void
    {
        $listener = $this->probe()->inertiaListener;
        $configuration = (new ReflectionProperty(InertiaRequestListener::class, 'configuration'))->getValue($listener);

        self::assertInstanceOf(InertiaConfiguration::class, $configuration);
        self::assertSame('host-bindings-app', $configuration->appId);

        $container = HostBindingsKernel::container();
        self::assertInstanceOf(ContainerBuilder::class, $container);
        $dispatcher = $container->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        self::assertContains(InertiaRequestListener::class, $this->listenerClasses($dispatcher, KernelEvents::REQUEST));
        self::assertContains(ControllerResultListener::class, $this->listenerClasses($dispatcher, KernelEvents::VIEW));
    }

    private function probe(): HostBindingsProbe
    {
        HostBindingsKernel::init();

        $probe = HostBindingsKernel::get(HostBindingsProbe::class);
        self::assertInstanceOf(HostBindingsProbe::class, $probe);

        return $probe;
    }

    /**
     * @return list<class-string>
     */
    private function listenerClasses(EventDispatcherInterface $dispatcher, string $event): array
    {
        $classes = [];

        foreach ($dispatcher->getListeners($event) as $listener) {
            if (\is_array($listener) && \is_object($listener[0])) {
                $classes[] = $listener[0]::class;
            }
        }

        return $classes;
    }
}
