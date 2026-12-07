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

use LogicException;
use Middag\Framework\Bus\Conformance\ConformanceCommand;
use Middag\Framework\Bus\Conformance\ConformanceCommandHandler;
use Middag\WordPress\Bus\WpActionSchedulerTransport;
use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Bus\WpMessengerTask;
use Middag\WordPress\Exception\WordPressConfigurationException;
use Middag\WordPress\Tests\Bus\Fixture\BusWiring;
use Middag\WordPress\Tests\Bus\Fixture\Recurring\PruneCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;

/**
 * WP-010, rules 6 and 30, without Action Scheduler; the three redelivery
 * hooks against the real package are in `Integration\Bus\WpRedeliveryTest`.
 *
 * @internal
 */
#[CoversClass(WpMessengerHooks::class)]
final class WpMessengerHooksTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['__wp_test_cron'] = [];
        $GLOBALS['__wp_test_scheduled_events'] = [];
        $GLOBALS['__wp_test_unscheduled_events'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_actions'], $GLOBALS['__wp_test_cron'], $GLOBALS['__wp_test_scheduled_events'], $GLOBALS['__wp_test_unscheduled_events']);
    }

    #[Test]
    public function hookNameIsComponentPrefixed(): void
    {
        self::assertSame('acme_messenger_envelope', WpMessengerHooks::hookFor('acme'));
        self::assertSame('globex_messenger_envelope', $this->hooks('globex')->hook());
    }

    #[Test]
    public function buildsNothingBeforeAHookFires(): void
    {
        $built = [];
        $hooks = new WpMessengerHooks(
            'acme',
            static function () use (&$built): never {
                $built[] = 'task';

                throw new LogicException('built');
            },
            static function () use (&$built): never {
                $built[] = 'redelivery';

                throw new LogicException('built');
            },
            new NullLogger(),
        );

        $hooks->register();

        self::assertSame([], $built);
        self::assertCount(1, $GLOBALS['__wp_test_actions']['acme_messenger_envelope']);
    }

    #[Test]
    public function aTransportAloneUsesTheFallback(): void
    {
        $wiring = new BusWiring();
        $hooks = $this->hooks('acme', $wiring->task());
        $hooks->register();

        // Without Action Scheduler, only the task hook is attached.
        self::assertSame(['acme_messenger_envelope'], array_keys($GLOBALS['__wp_test_actions']));

        // A WP-Cron message goes through its lease before the task runs.
        do_action('acme_messenger_envelope', $wiring->argument(new Envelope(new ConformanceCommand('cron')), WpActionSchedulerTransport::ORIGIN_WP_CRON));

        self::assertSame(['cron'], ConformanceCommandHandler::$handled);
        self::assertCount(1, $GLOBALS['__wp_test_scheduled_events'], 'the lease was renewed before the task');
        self::assertCount(1, $GLOBALS['__wp_test_unscheduled_events'], 'and removed when the task returned');
    }

    #[Test]
    public function bootFailsForACronDeclarationWithoutThePackage(): void
    {
        $hooks = new WpMessengerHooks('acme', static fn (): never => throw new LogicException(), static fn (): never => throw new LogicException(), new NullLogger(), needsActionScheduler: PruneCommand::class);

        try {
            $hooks->register();
            self::fail('A declaration that needs Action Scheduler must fail the boot without it.');
        } catch (WordPressConfigurationException $wordPressConfigurationException) {
            self::assertStringContainsString(PruneCommand::class, $wordPressConfigurationException->getMessage());
        }

        self::assertSame([], $GLOBALS['__wp_test_actions'], 'the assert runs before any hook');
    }

    private function hooks(string $component, ?WpMessengerTask $task = null): WpMessengerHooks
    {
        return new WpMessengerHooks(
            $component,
            static fn (): WpMessengerTask => $task ?? throw new LogicException('no task'),
            static fn (): never => throw new LogicException('no redelivery'),
            new NullLogger(),
        );
    }
}
