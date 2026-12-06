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

/**
 * A product whose discovery finds a facade on the default slot.
 */
final class DefaultSlotKernel extends FixtureProductKernel
{
    protected static function product(): WpProductOptions
    {
        return new WpProductOptions(pluginFile: self::PLUGIN_FILE, componentName: 'slotless', tablePrefix: 'slotless_');
    }

    protected static function moduleDirectories(): array
    {
        return [[__DIR__ . '/modules/slotless', 'Middag\WordPress\Tests\Fixture\Slotless\\']];
    }
}
