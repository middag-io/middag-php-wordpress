<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Bus\Fixture;

use Middag\Framework\Bus\Attribute\Delivery;
use Middag\Framework\Bus\Conformance\ConformanceCommand;
use Middag\Framework\Bus\Conformance\ConformanceCommandHandler;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\Enum\OnLost;
use Middag\Framework\Observability\Contract\ErrorReporterInterface;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Tests\Integration\Fixtures\RecordingErrorReporter;
use Middag\WordPress\Tests\Runtime\Fixture\FixturePluginKernel;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A plugin with a queue on a real WordPress and a real Action Scheduler: the
 * async transport, the durable failure transport on its table and two
 * handlers, as a plugin declares them.
 *
 * @internal
 */
final class QueueFixtureKernel extends FixturePluginKernel
{
    public const string COMPONENT = 'queue_it';

    public const string FAILURE_TABLE = 'queue_it_messenger_failures';

    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(
            pluginFile: self::PLUGIN_FILE,
            componentName: self::COMPONENT,
            tablePrefix: 'queue_it_',
            schemaVersion: 1,
            failureTable: true,
        );
    }

    protected static function messengerOptions(): MessengerOptions
    {
        return new MessengerOptions(
            transports: [
                'async' => new TransportOptions('wp-action-scheduler://default', retryStrategy: ['max_retries' => 1, 'delay' => 60_000, 'jitter' => 0.0]),
                'failed' => new TransportOptions('wp-failure://default?table=' . self::FAILURE_TABLE),
            ],
            failureTransport: 'failed',
            routing: [ConformanceCommand::class => ['async'], UserProbeCommand::class => ['async'], HeldCommand::class => ['async'], LongWorkCommand::class => ['async']],
            delivery: [LongWorkCommand::class => new Delivery(OnLost::Hold)],
        );
    }

    protected static function services(ContainerBuilder $builder): void
    {
        $builder->register(ErrorReporterInterface::class, RecordingErrorReporter::class);
        $builder->register(ConformanceCommandHandler::class, ConformanceCommandHandler::class)->setAutoconfigured(true);
        $builder->register(LongWorkHandler::class, LongWorkHandler::class)->setAutoconfigured(true)->setAutowired(true);
        $builder->register(UserProbeHandler::class, UserProbeHandler::class)->setAutoconfigured(true);
    }
}
