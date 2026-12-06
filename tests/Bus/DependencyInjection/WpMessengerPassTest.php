<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Bus\DependencyInjection;

use Middag\Framework\Bus\Attribute\RecurringCommand;
use Middag\Framework\Bus\DependencyInjection\MessengerConfigurator;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\RecurringCommandPass;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\WordPress\Bus\DependencyInjection\WpMessengerPass;
use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Bus\WpMessengerTask;
use Middag\WordPress\Bus\WpRecurringScheduler;
use Middag\WordPress\Exception\WordPressConfigurationException;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpProductOptions;
use Middag\WordPress\Tests\Bus\Fixture\Recurring\PruneCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * WP-010, rules 18, 27 and 31.
 *
 * @internal
 */
#[CoversClass(WpMessengerPass::class)]
final class WpMessengerPassTest extends TestCase
{
    #[Test]
    public function failsWithoutAFailureTransport(): void
    {
        $this->expectException(WordPressConfigurationException::class);
        $this->expectExceptionMessage('the transport "async" has no failure transport');

        $this->process(new MessengerOptions(['async' => new TransportOptions('wp-action-scheduler://default')]));
    }

    #[Test]
    public function failsForAnInMemoryFailureTransport(): void
    {
        foreach (['in-memory://', 'sync://'] as $dsn) {
            try {
                $this->process(new MessengerOptions(['async' => new TransportOptions('wp-action-scheduler://default'), 'failed' => new TransportOptions($dsn)], 'failed'));
                self::fail($dsn . ' must not be the failure transport of a host transport.');
            } catch (WordPressConfigurationException $wordPressConfigurationException) {
                self::assertStringContainsString('not a durable wp-failure:// transport', $wordPressConfigurationException->getMessage());
                self::assertStringContainsString("dbDelta(WpFailureTable::createSql(\$wpdb, 'acme_messenger_failures'))", $wordPressConfigurationException->getMessage(), 'the message prints the fix');
            }
        }
    }

    #[Test]
    public function failsForAnotherTable(): void
    {
        $this->expectException(WordPressConfigurationException::class);
        $this->expectExceptionMessage('uses the table "other_messenger_failures"');

        $this->process(new MessengerOptions(['async' => new TransportOptions('wp-action-scheduler://default'), 'failed' => new TransportOptions('wp-failure://default?table=other_messenger_failures')], 'failed'));
    }

    #[Test]
    public function passesWithTheProductsTable(): void
    {
        $builder = $this->process(new MessengerOptions(['async' => new TransportOptions('wp-action-scheduler://default'), 'failed' => new TransportOptions('wp-failure://default?table=acme_messenger_failures')], 'failed'));

        self::assertSame(['async'], $builder->getDefinition(WpMessengerTask::class)->getArgument(3), 'the task knows its host transports');
    }

    #[Test]
    public function schedulerTaskTagFails(): void
    {
        $builder = $this->builder(new MessengerOptions());
        $builder->register('acme.cleanup', stdClass::class)->addTag('scheduler.task');

        $this->expectException(WordPressConfigurationException::class);
        $this->expectExceptionMessage('acme.cleanup');

        (new WpMessengerPass('acme', 'acme_messenger_failures'))->process($builder);
    }

    #[Test]
    public function anInexpressibleDeclarationFailsTheCompile(): void
    {
        $builder = $this->builder(new MessengerOptions(), new RecurringCommand(every: 30));

        $this->expectException(WordPressConfigurationException::class);
        $this->expectExceptionMessage(PruneCommand::class);

        (new WpMessengerPass('acme', 'acme_messenger_failures'))->process($builder);
    }

    #[Test]
    public function thePlanIsCompiled(): void
    {
        $builder = $this->builder(new MessengerOptions(), new RecurringCommand(every: 600), new RecurringCommand(cron: '0 3 * * *'));

        (new WpMessengerPass('acme', 'acme_messenger_failures'))->process($builder);

        $plan = $builder->getDefinition(WpRecurringScheduler::class)->getArgument(1);
        self::assertIsArray($plan);
        self::assertCount(2, $plan);
        self::assertSame(['wp_cron_interval', 'action_scheduler_cron'], array_column($plan, 'target'));
        self::assertSame(PruneCommand::class, $builder->getDefinition(WpMessengerHooks::class)->getArgument(4), 'the cron declaration needs Action Scheduler');
    }

    #[Test]
    public function aProductWithoutRecurringCommandsBuildsNoScheduler(): void
    {
        $builder = $this->process(new MessengerOptions());

        self::assertNull($builder->getDefinition(WpMessengerHooks::class)->getArgument(3));
        self::assertNull($builder->getDefinition(WpMessengerHooks::class)->getArgument(4));
    }

    private function process(MessengerOptions $options): ContainerBuilder
    {
        $builder = $this->builder($options);
        (new WpMessengerPass('acme', 'acme_messenger_failures'))->process($builder);

        return $builder;
    }

    private function builder(MessengerOptions $options, RecurringCommand ...$recurring): ContainerBuilder
    {
        $builder = new ContainerBuilder();
        (new WpBootstrap(new WpComponentContext('acme', '1.0.0'), new WpProductOptions('/tmp/acme/acme.php', 'acme', 'acme_', 1, failureTable: true)))->configure($builder);
        MessengerDefinitions::register($builder);
        MessengerConfigurator::configure($builder, $options);

        if ($recurring !== []) {
            $definition = $builder->register(PruneCommand::class, PruneCommand::class);

            foreach ($recurring as $attribute) {
                $definition->addResourceTag(RecurringCommandPass::TAG, get_object_vars($attribute));
            }
        }

        (new RecurringCommandPass())->process($builder);

        return $builder;
    }
}
