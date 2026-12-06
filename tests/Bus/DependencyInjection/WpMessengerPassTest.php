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
use Middag\Framework\Bus\Conformance\ConformanceCommand;
use Middag\Framework\Bus\DependencyInjection\MessengerConfigurator;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\RecurringCommandPass;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\WordPress\Bus\DependencyInjection\WpMessengerPass;
use Middag\WordPress\Bus\WpMessengerTask;
use Middag\WordPress\Exception\WordPressConfigurationException;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpProductOptions;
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
    public function aRecurringDeclarationFailsTheCompile(): void
    {
        $builder = $this->builder(new MessengerOptions(), new RecurringCommand(every: 600, arguments: ['value' => 'nightly']));

        $this->expectException(WordPressConfigurationException::class);
        $this->expectExceptionMessage('No recurring command runs on WordPress yet; the messenger of acme declares #[RecurringCommand] on: ' . ConformanceCommand::class);

        (new WpMessengerPass('acme', 'acme_messenger_failures'))->process($builder);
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
            $definition = $builder->register(ConformanceCommand::class, ConformanceCommand::class);

            foreach ($recurring as $attribute) {
                $definition->addResourceTag(RecurringCommandPass::TAG, get_object_vars($attribute));
            }
        }

        (new RecurringCommandPass())->process($builder);

        return $builder;
    }
}
