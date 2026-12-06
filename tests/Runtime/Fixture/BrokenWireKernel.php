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

/**
 * Product whose wire() adds a hook and a shortcode, then throws.
 *
 * @internal
 */
final class BrokenWireKernel extends FixtureProductKernel
{
    public static int $wireCount = 0;

    protected static function product(): WpProductOptions
    {
        return new WpProductOptions(pluginFile: self::PLUGIN_FILE, componentName: 'broken', tablePrefix: 'broken_');
    }

    protected function wire(): void
    {
        ++self::$wireCount;
        $this->on('init', static function (): void {}, 7);
        $this->shortcode('broken_tag', static fn (): string => 'broken');

        throw new RuntimeException('wire failed');
    }
}
