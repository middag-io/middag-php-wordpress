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

use Middag\WordPress\Runtime\WpProductOptions;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A product over a chosen vendor directory, whose compile can be made to fail.
 *
 * @internal
 */
final class VersionKernel extends FixtureProductKernel
{
    public static ?string $vendor = null;

    public static bool $failBuild = false;

    protected static function product(): WpProductOptions
    {
        return new WpProductOptions(pluginFile: self::PLUGIN_FILE, componentName: 'versioned', tablePrefix: 'versioned_', vendorDirectory: self::$vendor);
    }

    protected static function services(ContainerBuilder $builder): void
    {
        if (self::$failBuild) {
            throw new RuntimeException('a library version broke the compile');
        }
    }
}
