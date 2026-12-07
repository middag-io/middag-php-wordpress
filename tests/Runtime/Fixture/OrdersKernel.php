<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture;

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Shared\Util\Environment;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Tests\Fixture\Orders\Widget;
use Psr\Clock\ClockInterface;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A plugin with one module row: records the state of the builder when its
 * explicit definitions run, and what the boot does after.
 *
 * @internal
 */
final class OrdersKernel extends FixturePluginKernel
{
    public const string ROOT = __DIR__ . '/modules/orders';

    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(pluginFile: self::PLUGIN_FILE, componentName: 'orders', tablePrefix: 'orders_');
    }

    protected static function moduleDirectories(): array
    {
        return [[self::ROOT, 'Middag\WordPress\Tests\Fixture\Orders\\']];
    }

    protected static function hostEntries(): array
    {
        return [Widget::class];
    }

    protected static function services(ContainerBuilder $builder): void
    {
        BootRecorder::$events[] = 'build';
        BootRecorder::$atBuild = [
            'hint' => (new ReflectionProperty(Environment::class, 'hostHint'))->getValue(),
            'bootstrap' => $builder->hasDefinition(ConnectionAdapterInterface::class),
            'messenger' => $builder->has('messenger.bus.default'),
            'discovery' => $builder->hasDefinition(Widget::class),
            'defaults' => $builder->has(ClockInterface::class),
            'kernelPasses' => $builder->has('http_kernel'),
        ];

        $builder->register(Widget::class, Widget::class)->setProperty('origin', 'explicit');
    }

    protected function wire(): void
    {
        BootRecorder::$events[] = 'wire';
    }
}
