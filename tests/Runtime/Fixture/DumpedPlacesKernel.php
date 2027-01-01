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

use Middag\WordPress\Runtime\WpPluginOptions;

/**
 * A plugin whose modules declare places of personal data, and whose container
 * is dumped.
 *
 * @internal
 */
final class DumpedPlacesKernel extends FixturePluginKernel
{
    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(
            pluginFile: self::PLUGIN_FILE,
            componentName: 'dumped-places',
            tablePrefix: 'dumped_places_',
            vendorDirectory: DumpKernel::VENDOR,
            containerDirectory: DumpKernel::$directory,
        );
    }

    protected static function moduleDirectories(): array
    {
        return [[\dirname(__DIR__, 2) . '/Integration/Privacy/Fixture', 'Middag\WordPress\Tests\Integration\Privacy\Fixture\Places\\', 'sourceDirectory' => 'Places']];
    }
}
