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

use Middag\WordPress\Runtime\WpPluginOptions;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A plugin over a chosen vendor directory, whose compile can be made to fail.
 *
 * @internal
 */
final class VersionKernel extends FixturePluginKernel
{
    public static ?string $vendor = null;

    public static bool $failBuild = false;

    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(pluginFile: self::PLUGIN_FILE, componentName: 'versioned', tablePrefix: 'versioned_', vendorDirectory: self::$vendor);
    }

    protected static function services(ContainerBuilder $builder): void
    {
        if (self::$failBuild) {
            throw new RuntimeException('a library version broke the compile');
        }
    }
}
