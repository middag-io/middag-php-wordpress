<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Bus;

use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\DependencyInjection\MessengerAutoconfiguration;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\WordPress\Bus\WpActionSchedulerTransport;
use Middag\WordPress\Bus\WpActionSchedulerTransportFactory;
use Middag\WordPress\Bus\WpFailureTransportFactory;
use Middag\WordPress\Exception\WordPressConfigurationException;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpProductOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\ResolveInstanceofConditionalsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * WP-010, rule 1.
 *
 * @internal
 */
#[CoversClass(WpActionSchedulerTransportFactory::class)]
final class WpActionSchedulerTransportFactoryTest extends TestCase
{
    #[Test]
    public function supportsItsDsn(): void
    {
        $factory = new WpActionSchedulerTransportFactory('acme');

        self::assertTrue($factory->supports('wp-action-scheduler://default', []));
        self::assertFalse($factory->supports('doctrine://default', []));
        self::assertInstanceOf(WpActionSchedulerTransport::class, $factory->createTransport('wp-action-scheduler://default', ['transport_name' => 'async'], new CommandSerializer()));
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function requiresTheTransportName(): void
    {
        foreach ([[], ['transport_name' => ''], ['transport_name' => 'Async'], ['transport_name' => 'a b'], ['transport_name' => str_repeat('a', 41)]] as $options) {
            try {
                (new WpActionSchedulerTransportFactory('acme'))->createTransport('wp-action-scheduler://default', $options, new CommandSerializer());
                self::fail('A missing or invalid transport name must be refused: ' . json_encode($options));
            } catch (WordPressConfigurationException) {
            }
        }
    }

    #[Test]
    public function refusesOptionsAndHosts(): void
    {
        foreach (['wp-action-scheduler://other', 'wp-action-scheduler://default?queue=x', 'wp-action-scheduler://default/path', 'wp-action-scheduler://user@default'] as $dsn) {
            try {
                (new WpActionSchedulerTransportFactory('acme'))->createTransport($dsn, ['transport_name' => 'async'], new CommandSerializer());
                self::fail($dsn . ' must be refused');
            } catch (WordPressConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(WordPressConfigurationException::class);
        (new WpActionSchedulerTransportFactory('acme'))->createTransport('wp-action-scheduler://default', ['transport_name' => 'async', 'auto_setup' => true], new CommandSerializer());
    }

    #[Test]
    public function isTaggedAsATransportFactory(): void
    {
        $builder = new ContainerBuilder();
        (new WpBootstrap(new WpComponentContext('acme', '1.0.0'), new WpProductOptions('/tmp/acme/acme.php', 'acme', 'acme_')))->configure($builder);
        MessengerDefinitions::register($builder);
        (new ResolveInstanceofConditionalsPass())->process($builder);

        foreach ([WpActionSchedulerTransportFactory::class, WpFailureTransportFactory::class] as $id) {
            self::assertTrue($builder->getDefinition($id)->hasTag(MessengerAutoconfiguration::TRANSPORT_FACTORY_TAG), $id);
        }
    }
}
