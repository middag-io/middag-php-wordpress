<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture;

use Closure;
use Middag\WordPress\Runtime\WpPluginOptions;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A plugin that registers what the test says.
 *
 * @internal
 */
final class ReadyServiceKernel extends FixturePluginKernel
{
    /** @var null|Closure(ContainerBuilder): void */
    public static ?Closure $services = null;

    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(pluginFile: self::PLUGIN_FILE, componentName: 'ready', tablePrefix: 'ready_');
    }

    protected static function services(ContainerBuilder $builder): void
    {
        if (self::$services instanceof Closure) {
            (self::$services)($builder);
        }
    }
}
