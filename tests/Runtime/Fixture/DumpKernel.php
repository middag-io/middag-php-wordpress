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
use Middag\WordPress\Tests\Fixture\Orders\Widget;

/**
 * A product whose library fingerprint can be computed, so its container is
 * dumped into the directory a test sets.
 *
 * @internal
 */
final class DumpKernel extends FixtureProductKernel
{
    public const string VENDOR = __DIR__ . '/dump-vendor';

    public static ?string $directory = null;

    protected static function product(): WpProductOptions
    {
        return new WpProductOptions(
            pluginFile: self::PLUGIN_FILE,
            componentName: 'dumped',
            tablePrefix: 'dumped_',
            vendorDirectory: self::VENDOR,
            containerDirectory: self::$directory,
        );
    }

    protected static function moduleDirectories(): array
    {
        return [[OrdersKernel::ROOT, 'Middag\WordPress\Tests\Fixture\Orders\\']];
    }

    protected static function hostEntries(): array
    {
        return [Widget::class];
    }
}
