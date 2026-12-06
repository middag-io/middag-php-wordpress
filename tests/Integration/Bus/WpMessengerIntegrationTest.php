<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Bus;

use ActionScheduler;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Conformance\ConformanceCommand;
use Middag\Framework\Bus\Conformance\ConformanceCommandHandler;
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\WordPress\Bus\WpActionSchedulerTransport;
use Middag\WordPress\Bus\WpFailureTransport;
use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Bus\WpMessengerTask;
use Middag\WordPress\Bus\WpRedelivery;
use Middag\WordPress\Tests\Integration\Bus\Fixture\QueueFixtureKernel;
use Middag\WordPress\Tests\Integration\Bus\Fixture\UserProbeCommand;
use Middag\WordPress\Tests\Integration\Bus\Fixture\UserProbeHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * WP-010, end to end on a real WordPress with Action Scheduler: a product
 * that declares its queue in `MessengerOptions` sends, runs, retries and
 * fails messages through the compiled container, and the failure is kept in
 * the product's table with its user.
 *
 * @internal
 */
#[CoversClass(WpActionSchedulerTransport::class)]
#[CoversClass(WpMessengerTask::class)]
#[CoversClass(WpMessengerHooks::class)]
final class WpMessengerIntegrationTest extends MessengerIntegrationTestCase
{
    #[Test]
    public function sendRunRetryAndFail(): void
    {
        $this->bootProduct();
        $admin = get_user_by('login', 'admin');
        self::assertNotFalse($admin);

        // An async command is handled on the next tick, as its user.
        $this->bus()->dispatch(new UserProbeCommand('ok'), [new UserContextStamp($admin->ID)]);
        self::assertSame([], UserProbeHandler::$runs, 'queued, not handled inline');
        [$action] = self::actions();
        self::runAction($action);
        self::assertSame([['ok', $admin->ID]], UserProbeHandler::$runs);
        self::assertSame(0, get_current_user_id(), 'the previous user is back after the run');

        // A recoverable failure is sent again by Symfony's retry strategy.
        $this->bus()->dispatch(new ConformanceCommand('later', ConformanceCommand::RECOVERABLE));
        [$recoverable] = self::actions();
        self::runAction($recoverable);
        $retries = self::actions();
        self::assertCount(1, $retries, 'the retry is a new action');
        $retry = (new CommandSerializer())->decode(self::argumentOf($retries[0]));
        self::assertSame(1, $retry->last(RedeliveryStamp::class)?->getRetryCount());
        ActionScheduler::store()->delete_action((string) $retries[0]);

        // An unrecoverable one goes to the failure transport, with its user.
        $this->bus()->dispatch(new UserProbeCommand('doomed', true), [new UserContextStamp($admin->ID)]);
        [$doomed] = self::actions();
        self::runAction($doomed);
        self::assertSame([], self::actions(), 'the failed message left the host queue');
        self::assertSame([], self::actions('failed'), 'the action completed: the task did not rethrow');
        self::assertSame([['ok', $admin->ID], ['doomed', $admin->ID]], UserProbeHandler::$runs);

        // The product's table keeps it with its user.
        $failure = new WpFailureTransport($GLOBALS['wpdb'], QueueFixtureKernel::FAILURE_TABLE, new CommandSerializer(), new NullLogger());
        $failed = [...$failure->all()];
        self::assertCount(1, $failed);
        self::assertInstanceOf(UserProbeCommand::class, $failed[0]->getMessage());
        self::assertSame($admin->ID, $failed[0]->last(UserContextStamp::class)?->getUserId());
    }

    #[Test]
    public function aFatalErrorIsRedelivered(): void
    {
        $this->bootProduct();
        $this->bus()->dispatch(new ConformanceCommand('fatal'), [new UserContextStamp('550e8400-e29b-41d4-a716-446655440000')]);
        [$action] = self::actions();

        // What ActionScheduler_FatalErrorMonitor does on shutdown after a fatal error.
        ActionScheduler::store()->mark_failure((string) $action);
        do_action('action_scheduler_unexpected_shutdown', $action, ['type' => E_ERROR, 'message' => 'Allowed memory size exhausted', 'file' => __FILE__, 'line' => __LINE__]);

        self::assertSame([], self::actions('failed'), 'the failed action is deleted');
        [$copy] = self::actions();
        $argument = self::argumentOf($copy);
        self::assertSame(1, $argument['redelivery']);
        self::assertGreaterThanOrEqual(time() + WpRedelivery::delay(0) - 2, ActionScheduler::store()->get_date((string) $copy)->getTimestamp());

        // The copy carries the same message and the same user, with its type.
        $envelope = (new CommandSerializer())->decode($argument);
        self::assertSame('550e8400-e29b-41d4-a716-446655440000', $envelope->last(UserContextStamp::class)?->getUserId());
        self::runAction($copy);
        self::assertSame([], ConformanceCommandHandler::$handled, 'a UUID is not a WordPress user: unrecoverable, never handled');
        self::assertSame('1', $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM ' . $GLOBALS['wpdb']->prefix . QueueFixtureKernel::FAILURE_TABLE));
    }

    #[Test]
    public function theWpCronFallbackDelivers(): void
    {
        $this->bootProduct();
        $hook = WpMessengerHooks::hookFor(QueueFixtureKernel::COMPONENT);
        $transport = new WpActionSchedulerTransport('async', $hook, QueueFixtureKernel::COMPONENT, new CommandSerializer(), false);

        $transport->send(new Envelope(new UserProbeCommand('cron'), [new UserContextStamp(1)]));

        $events = self::cronEvents($hook);
        self::assertCount(2, $events, 'the message and its lease');
        self::assertSame([], self::actions(), 'nothing on Action Scheduler');

        usort($events, static fn (array $a, array $b): int => $a['timestamp'] <=> $b['timestamp']);
        self::runCronEvent($events[0]['timestamp'], $hook, $events[0]['args']);

        self::assertSame([['cron', 1]], UserProbeHandler::$runs, 'delivered by WP-Cron, through the hook the kernel attached, as its user');
        self::assertSame([], self::cronEvents($hook), 'the lease of send() and the renewed one are gone after a good run');
    }
}
