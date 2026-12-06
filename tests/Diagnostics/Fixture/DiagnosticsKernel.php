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

use Middag\WordPress\Runtime\WpProductOptions;
use Middag\WordPress\Tests\Runtime\Fixture\FixtureProductKernel;

/**
 * Kernel subclass the diagnostics tests boot or leave unbooted.
 *
 * @internal
 */
final class DiagnosticsKernel extends FixtureProductKernel
{
    protected static function product(): WpProductOptions
    {
        return new WpProductOptions(pluginFile: self::PLUGIN_FILE, componentName: 'diagnostics', tablePrefix: 'diagnostics_');
    }
}
