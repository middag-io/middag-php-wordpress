<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Database\Fixture;

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Tests\Runtime\Fixture\FixturePluginKernel;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * A plugin that reads its own connection adapter, transaction manager and ways out,
 * as its container binds them over the global `$wpdb`.
 *
 * @internal
 */
abstract class TransactionKernel extends FixturePluginKernel
{
    public const string COMPONENT = '';

    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(
            pluginFile: self::PLUGIN_FILE,
            componentName: static::COMPONENT,
            tablePrefix: str_replace('-', '_', static::COMPONENT) . '_',
        );
    }

    protected static function hostEntries(): array
    {
        return [ConnectionAdapterInterface::class, TransactionManagerInterface::class, TransportInterface::class, HttpClientInterface::class];
    }
}
