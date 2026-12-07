<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Diagnostics\Fixture;

use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Tests\Runtime\Fixture\FixturePluginKernel;

/**
 * Kernel subclass the diagnostics tests boot or leave unbooted.
 *
 * @internal
 */
final class DiagnosticsKernel extends FixturePluginKernel
{
    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(pluginFile: self::PLUGIN_FILE, componentName: 'diagnostics', tablePrefix: 'diagnostics_');
    }
}
