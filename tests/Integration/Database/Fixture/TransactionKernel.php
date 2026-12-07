<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Database\Fixture;

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Middag\WordPress\Runtime\WpProductOptions;
use Middag\WordPress\Tests\Runtime\Fixture\FixtureProductKernel;

/**
 * A product that reads its own connection adapter and transaction manager,
 * as its container binds them over the global `$wpdb`.
 *
 * @internal
 */
abstract class TransactionKernel extends FixtureProductKernel
{
    public const string COMPONENT = '';

    protected static function product(): WpProductOptions
    {
        return new WpProductOptions(
            pluginFile: self::PLUGIN_FILE,
            componentName: static::COMPONENT,
            tablePrefix: str_replace('-', '_', static::COMPONENT) . '_',
        );
    }

    protected static function hostEntries(): array
    {
        return [ConnectionAdapterInterface::class, TransactionManagerInterface::class];
    }
}
