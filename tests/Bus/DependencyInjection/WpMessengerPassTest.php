<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Bus\DependencyInjection;

use LogicException;
use Middag\Framework\Bus\Attribute\RecurringCommand;
use Middag\Framework\Bus\Conformance\ConformanceCommand;
use Middag\Framework\Bus\DependencyInjection\MessengerConfigurator;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\RecurringCommandPass;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Privacy\StoredMessagesPlace;
use Middag\WordPress\Bus\DependencyInjection\WpMessengerPass;
use Middag\WordPress\Bus\WpFailureRoute;
use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Bus\WpMessengerTask;
use Middag\WordPress\Bus\WpRecurringScheduler;
use Middag\WordPress\Bus\WpStoredMessages;
use Middag\WordPress\Exception\WordPressConfigurationException;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Tests\Bus\Fixture\ExternalDurableFailureTransportFactory;
use Middag\WordPress\Tests\Bus\Fixture\Recurring\PruneCommand;
use Middag\WordPress\Tests\Bus\Fixture\VolatileFailureTransportFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * WP-010, rules 18, 27 and 31.
 *
 * @internal
 */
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
    public function failsForAFailureTransportThatIsNotDurable(): void
    {
        foreach (['in-memory://', 'sync://', VolatileFailureTransportFactory::SCHEME . 'default'] as $dsn) {
            try {
                $this->process(new MessengerOptions(['async' => new TransportOptions('wp-action-scheduler://default'), 'failed' => new TransportOptions($dsn)], 'failed'), withPluginFactories: true);
                self::fail($dsn . ' must not be the failure transport of a host transport.');
            } catch (WordPressConfigurationException $wordPressConfigurationException) {
                self::assertStringContainsString('of "async" is ' . substr($dsn, 0, (int) strpos($dsn, '://') + 3) . ', not a durable failure transport', $wordPressConfigurationException->getMessage());
                self::assertStringContainsString('durable schemes here: example-failed://, wp-failure://', $wordPressConfigurationException->getMessage());
                self::assertStringContainsString('DurableFailureTransportFactoryInterface', $wordPressConfigurationException->getMessage(), 'the message names the contract');
                self::assertStringContainsString("dbDelta(WpFailureTable::createSql(\$wpdb, 'acme_messenger_failures'))", $wordPressConfigurationException->getMessage(), 'the message prints the fix');
            }
        }
    }

    #[Test]
    public function passesWithAnExternalDurableFailureTransport(): void
    {
        $builder = $this->process(new MessengerOptions(['async' => new TransportOptions('wp-action-scheduler://default'), 'failed' => new TransportOptions(ExternalDurableFailureTransportFactory::SCHEME . 'default')], 'failed'), withPluginFactories: true);

        $locator = $builder->getDefinition(WpFailureRoute::class)->getArgument(0);
        self::assertInstanceOf(ServiceLocatorArgument::class, $locator);
        self::assertSame('messenger.transport.failed', (string) $locator->getValues()['async'], 'the route sends a failure to the external transport');
    }

    #[Test]
    public function failsForAnotherTable(): void
    {
        $this->expectException(WordPressConfigurationException::class);
        $this->expectExceptionMessage('uses the table "other_messenger_failures"');

        $this->process(new MessengerOptions(['async' => new TransportOptions('wp-action-scheduler://default'), 'failed' => new TransportOptions('wp-failure://default?table=other_messenger_failures')], 'failed'));
    }

    #[Test]
    public function passesWithThePluginsTable(): void
    {
        $builder = $this->process(new MessengerOptions(['async' => new TransportOptions('wp-action-scheduler://default'), 'failed' => new TransportOptions('wp-failure://default?table=acme_messenger_failures')], 'failed'));

        self::assertSame(['async'], $builder->getDefinition(WpMessengerTask::class)->getArgument(3), 'the task knows its host transports');

        $locator = $builder->getDefinition(WpFailureRoute::class)->getArgument(0);
        self::assertInstanceOf(ServiceLocatorArgument::class, $locator);
        self::assertSame(['async'], array_keys($locator->getValues()), 'the route knows the failure transport of each host transport');
        self::assertSame('messenger.transport.failed', (string) $locator->getValues()['async']);
    }

    #[Test]
    public function aMissingTopologyFailsTheCompile(): void
    {
        $builder = $this->builder($this->hostOptions());
        $builder->getParameterBag()->remove(MessengerConfigurator::TRANSPORTS_PARAMETER);

        $this->expectCompileFailure($builder, '/"async" is not in the messenger topology|transports/');
    }

    #[Test]
    public function aTransportMissingFromTheTopologyFailsTheCompile(): void
    {
        $builder = $this->builder($this->hostOptions());
        $metadata = $builder->getParameter(MessengerConfigurator::TRANSPORTS_PARAMETER);
        self::assertIsArray($metadata);
        unset($metadata['async']);
        $builder->setParameter(MessengerConfigurator::TRANSPORTS_PARAMETER, $metadata);

        $this->expectCompileFailure($builder, '/"async" is not in the messenger topology|async/');
    }

    #[Test]
    public function anUnreadableDsnFailsTheCompile(): void
    {
        $builder = $this->builder($this->hostOptions());
        $metadata = $builder->getParameter(MessengerConfigurator::TRANSPORTS_PARAMETER);
        self::assertIsArray($metadata);
        $metadata['async']['dsn'] = ['wp-action-scheduler://default'];
        $builder->setParameter(MessengerConfigurator::TRANSPORTS_PARAMETER, $metadata);

        $this->expectCompileFailure($builder, '/DSN .*"async"|"async".*DSN|dsn/i');
    }

    #[Test]
    public function aSchemeFromAPlaceholderFailsTheCompile(): void
    {
        foreach (['%env(QUEUE_DSN)%', '%queue.dsn%'] as $dsn) {
            $builder = $this->builder(new MessengerOptions(['async' => new TransportOptions($dsn), 'failed' => new TransportOptions('wp-failure://default?table=acme_messenger_failures')], 'failed'));

            $this->expectCompileFailure($builder, '/the DSN of the transport "async" does not start with a literal scheme/');
        }
    }

    #[Test]
    public function aPlaceholderAfterALiteralSchemeKeepsTheCredentialOutOfTheDsn(): void
    {
        $builder = $this->builder(new MessengerOptions([
            'async' => new TransportOptions('wp-action-scheduler://default'),
            'failed' => new TransportOptions('wp-failure://default?table=acme_messenger_failures'),
            'redis' => new TransportOptions('redis://%env(QUEUE_AUTH)%@%env(QUEUE_HOST)%:6379/messages'),
        ], 'failed'));

        (new WpMessengerPass('acme', 'acme_messenger_failures'))->process($builder);

        self::assertSame(['async'], $builder->getDefinition(WpMessengerTask::class)->getArgument(3), 'a redis transport with its credential in an environment variable is accepted, and is not a host one');
    }

    #[Test]
    public function theErrorNamesOnlyTheSchemeOfAFailureDsn(): void
    {
        $builder = $this->builder(new MessengerOptions(['async' => new TransportOptions('wp-action-scheduler://default'), 'failed' => new TransportOptions('redis://user:s3cr3t@cache:6379/failed')], 'failed'));

        try {
            (new WpMessengerPass('acme', 'acme_messenger_failures'))->process($builder);
            self::fail('A redis failure transport is not a durable one.');
        } catch (WordPressConfigurationException $wordPressConfigurationException) {
            self::assertStringContainsString('is redis://, not a durable failure transport', $wordPressConfigurationException->getMessage());
            self::assertStringNotContainsString('s3cr3t', $wordPressConfigurationException->getMessage());
            self::assertStringNotContainsString('user', $wordPressConfigurationException->getMessage());
        }
    }

    #[Test]
    public function theSchedulersOwnReceiversAreNotTransportsOfTheComposition(): void
    {
        $builder = $this->builder($this->hostOptions());
        $builder->register('messenger.transport.scheduler_default', stdClass::class)->addTag('messenger.receiver');

        (new WpMessengerPass('acme', 'acme_messenger_failures'))->process($builder);

        self::assertSame(['async'], $builder->getDefinition(WpMessengerTask::class)->getArgument(3));
    }

    #[Test]
    public function theDsnOfAnAdapterDefinitionIsReadFromTheTopology(): void
    {
        $builder = $this->builder($this->hostOptions());
        $builder->getDefinition('messenger.transport.async')->setArguments([['options' => []], 'something else']);

        (new WpMessengerPass('acme', 'acme_messenger_failures'))->process($builder);

        self::assertSame(['async'], $builder->getDefinition(WpMessengerTask::class)->getArgument(3), 'a host transport is recognised by its declared DSN, not by the shape of its definition');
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
        self::assertSame(PruneCommand::class, $builder->getDefinition(WpMessengerHooks::class)->getArgument(7), 'the cron declaration needs Action Scheduler');
    }

    #[Test]
    public function aPluginWithoutRecurringCommandsBuildsNoScheduler(): void
    {
        $builder = $this->process(new MessengerOptions());

        self::assertNull($builder->getDefinition(WpMessengerHooks::class)->getArgument(6));
        self::assertNull($builder->getDefinition(WpMessengerHooks::class)->getArgument(7));
    }

    #[Test]
    public function aRecurringDeclarationWithoutTheCatalogFailsTheCompile(): void
    {
        $builder = $this->builder(new MessengerOptions());
        $builder->register(ConformanceCommand::class, ConformanceCommand::class)
            ->addResourceTag(RecurringCommandPass::TAG, get_object_vars(new RecurringCommand(every: 600, arguments: ['value' => 'nightly'])));

        self::assertFalse($builder->hasDefinition(RecurringCommandCatalog::class), 'no catalog: the framework pass did not run');

        $this->expectException(WordPressConfigurationException::class);
        $this->expectExceptionMessage("are not in the framework's catalog, so none would run: " . ConformanceCommand::class);

        (new WpMessengerPass('acme', 'acme_messenger_failures'))->process($builder);
    }

    #[Test]
    #[DataProvider('storesOfAPlugin')]
    public function thePlaceOfTheMessagesIsThereWhenThePluginHasAStore(bool $queue, ?string $table, bool $there): void
    {
        $builder = $this->builder($queue ? new MessengerOptions(['async' => new TransportOptions('wp-action-scheduler://default'), 'failed' => new TransportOptions(ExternalDurableFailureTransportFactory::SCHEME . 'default')], 'failed') : new MessengerOptions());
        $builder->register(ExternalDurableFailureTransportFactory::class, ExternalDurableFailureTransportFactory::class)->addTag('messenger.transport_factory');
        (new WpMessengerPass('acme', $table))->process($builder);

        self::assertSame([$there, $there], [$builder->hasDefinition(WpStoredMessages::class), $builder->hasDefinition(StoredMessagesPlace::class)]);

        if ($there) {
            self::assertSame($table, $builder->getDefinition(WpStoredMessages::class)->getArgument(1));
        }
    }

    /**
     * @return iterable<string, array{bool, null|string, bool}>
     */
    public static function storesOfAPlugin(): iterable
    {
        yield 'a queue and a failure table' => [true, 'acme_messenger_failures', true];

        yield 'only a queue' => [true, null, true];

        yield 'only a failure table' => [false, 'acme_messenger_failures', true];

        yield 'neither' => [false, null, false];
    }

    private function expectCompileFailure(ContainerBuilder $builder, string $pattern): void
    {
        try {
            (new WpMessengerPass('acme', 'acme_messenger_failures'))->process($builder);
            self::fail('The compile must stop.');
        } catch (LogicException|WordPressConfigurationException $exception) {
            self::assertMatchesRegularExpression($pattern, $exception->getMessage());
        }
    }

    private function process(MessengerOptions $options, bool $withPluginFactories = false): ContainerBuilder
    {
        $builder = $this->builder($options);

        if ($withPluginFactories) {
            foreach ([ExternalDurableFailureTransportFactory::class, VolatileFailureTransportFactory::class] as $factory) {
                $builder->register($factory, $factory)->addTag('messenger.transport_factory');
            }
        }

        (new WpMessengerPass('acme', 'acme_messenger_failures'))->process($builder);

        return $builder;
    }

    private function hostOptions(): MessengerOptions
    {
        return new MessengerOptions(['async' => new TransportOptions('wp-action-scheduler://default'), 'failed' => new TransportOptions('wp-failure://default?table=acme_messenger_failures')], 'failed');
    }

    private function builder(MessengerOptions $options, RecurringCommand ...$recurring): ContainerBuilder
    {
        $builder = new ContainerBuilder();
        (new WpBootstrap(new WpComponentContext('acme', '1.0.0'), new WpPluginOptions('/tmp/acme/acme.php', 'acme', 'acme_', 1, failureTable: true)))->configure($builder);
        MessengerDefinitions::register($builder);
        MessengerConfigurator::configure($builder, $options);

        if ($recurring !== []) {
            $definition = $builder->register(PruneCommand::class, PruneCommand::class);

            foreach ($recurring as $attribute) {
                $definition->addResourceTag(RecurringCommandPass::TAG, get_object_vars($attribute));
            }

            (new RecurringCommandPass())->process($builder);
        }

        return $builder;
    }
}
