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
use Middag\WordPress\Tests\Fixture\Billing\Invoice;

/**
 * A plugin whose module holds a file discovery refuses, kept out
 * by the row's `exclude` while {@see $exclude} is true.
 *
 * @internal
 */
final class BillingKernel extends FixturePluginKernel
{
    public static bool $exclude = true;

    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(pluginFile: self::PLUGIN_FILE, componentName: 'billing', tablePrefix: 'billing_');
    }

    protected static function moduleDirectories(): array
    {
        $row = [__DIR__ . '/modules/billing', 'Middag\WordPress\Tests\Fixture\Billing\\'];

        return [self::$exclude ? [...$row, 'exclude' => ['Broken']] : $row];
    }

    protected static function hostEntries(): array
    {
        return [Invoice::class];
    }
}
