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

use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpGlobals;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Runtime\WpProductOptions;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeKernel;
use Middag\WordPress\Tests\Runtime\Fixture\BootRecorder;
use Middag\WordPress\Tests\Runtime\Fixture\OrdersKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use wpdb;

/**
 * WP-011, "`WpBootstrap`": the container holds factories for WordPress
 * values, never the values.
 *
 * @internal
 */
#[CoversClass(WpBootstrap::class)]
#[CoversClass(WpKernel::class)]
final class ContainerDumpHoldsNoConfigTest extends TestCase
{
    protected function setUp(): void
    {
        WpKernel::resetAll();
        BootRecorder::reset();
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        BootRecorder::reset();
    }

    #[Test]
    public function wpdbIsARuntimeFactory(): void
    {
        $builder = new ContainerBuilder();
        (new WpBootstrap(
            new WpComponentContext('orders', '1.0.0', \dirname(OrdersKernel::PLUGIN_FILE)),
            new WpProductOptions(pluginFile: OrdersKernel::PLUGIN_FILE, componentName: 'orders', tablePrefix: 'orders_'),
        ))->configure($builder);
        $definition = $builder->getDefinition(WpBootstrap::WPDB_ID);

        self::assertSame([WpGlobals::class, 'wpdb'], $definition->getFactory());
        self::assertFalse($definition->isSynthetic());
        self::assertFalse($builder->hasDefinition('wordpress.wpdb'));
    }

    #[Test]
    public function onlyTheKernelIsSynthetic(): void
    {
        OrdersKernel::init();
        $container = OrdersKernel::container();
        self::assertInstanceOf(ContainerBuilder::class, $container);

        $synthetic = [];

        foreach ($container->getDefinitions() as $id => $definition) {
            if ($definition->isSynthetic() && $id !== 'service_container') {
                $synthetic[] = $id;
            }
        }

        // The kernel's own synthetic definition is replaced by the instance.
        self::assertSame([], $synthetic);
        self::assertSame(OrdersKernel::get(WpKernel::class), OrdersKernel::get(WpKernel::class));
    }

    #[Test]
    public function noDefinitionArgumentHoldsAWordPressValue(): void
    {
        AcmeKernel::init();
        $container = AcmeKernel::container();
        self::assertInstanceOf(ContainerBuilder::class, $container);

        $wordpressValues = [ABSPATH];
        $found = [];

        foreach ($container->getDefinitions() as $id => $definition) {
            $this->scan($id, [...$definition->getArguments(), ...$definition->getProperties()], $wordpressValues, $found);
        }

        self::assertSame([], $found);
    }

    /**
     * @param array<mixed> $values
     * @param list<string> $wordpressValues
     * @param list<string> $found
     */
    private function scan(string $id, array $values, array $wordpressValues, array &$found): void
    {
        foreach ($values as $value) {
            if (\is_array($value)) {
                $this->scan($id, $value, $wordpressValues, $found);
            } elseif ($value instanceof wpdb || (\is_object($value) && str_starts_with($value::class, 'WP_'))) {
                $found[] = $id . ': ' . $value::class;
            } elseif (\is_string($value) && \in_array($value, $wordpressValues, true)) {
                $found[] = $id . ': ' . $value;
            }
        }
    }
}
