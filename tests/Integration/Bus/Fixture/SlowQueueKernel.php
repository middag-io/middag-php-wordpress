<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Bus\Fixture;

use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Tests\Runtime\Fixture\FixturePluginKernel;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A plugin whose recurring command goes to its queue.
 *
 * @internal
 */
final class SlowQueueKernel extends FixturePluginKernel
{
    public const string COMPONENT = 'slow_it';

    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(pluginFile: self::PLUGIN_FILE, componentName: self::COMPONENT, tablePrefix: 'slow_it_', schemaVersion: 1, failureTable: true);
    }

    protected static function messengerOptions(): MessengerOptions
    {
        return new MessengerOptions(
            transports: [
                'async' => new TransportOptions('wp-action-scheduler://default', retryStrategy: ['max_retries' => 1, 'delay' => 45_000, 'jitter' => 0.0]),
                'failed' => new TransportOptions('wp-failure://default?table=slow_it_messenger_failures'),
            ],
            failureTransport: 'failed',
            routing: [SlowCommand::class => ['async']],
        );
    }

    protected static function services(ContainerBuilder $builder): void
    {
        $builder->register(SlowCommand::class, SlowCommand::class)->setAutoconfigured(true);
        $builder->register(SlowHandler::class, SlowHandler::class)->setAutoconfigured(true);
    }
}
