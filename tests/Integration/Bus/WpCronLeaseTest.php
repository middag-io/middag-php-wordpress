<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Bus;

use Closure;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Conformance\ConformanceCommand;
use Middag\Framework\Bus\Conformance\ConformanceCommandHandler;
use Middag\WordPress\Bus\WpActionSchedulerTransport;
use Middag\WordPress\Bus\WpCronLease;
use Middag\WordPress\Bus\WpFailureRoute;
use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Bus\WpMessengerTask;
use Middag\WordPress\Bus\WpRedelivery;
use Middag\WordPress\Database\WpNamedLock;
use Middag\WordPress\Exception\WpTransportException;
use Middag\WordPress\Tests\Bus\Fixture\BusWiring;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use Middag\WordPress\Tests\Integration\Bus\Fixture\HeldCommand;
use Middag\WordPress\Tests\Integration\EndsAConnection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Messenger\Worker;
use WP_Error;
use wpdb;

/**
 * WP-010, rules 6 and 12, the WP-Cron lease against the real cron array.
 *
 * @internal
 */
final class WpCronLeaseTest extends MessengerIntegrationTestCase
{
    use EndsAConnection;

    private string $hook = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->hook = WpMessengerHooks::hookFor(self::GROUP);
    }

    #[Test]
    public function theLeaseIsRenewedBeforeTheTaskIsBuilt(): void
    {
        [$original] = $this->send();
        $seen = [];
        $lease = new WpCronLease(self::GROUP, function () use (&$seen): WpMessengerTask {
            $seen = array_map(static fn (array $event): array => $event['args'][0], self::cronEvents($this->hook));

            return (new BusWiring())->task();
        }, new NullLogger());

        $this->runCronEventThrough($lease, $original);

        self::assertCount(1, $seen, 'when the task was built, exactly one lease was pending: the renewed one');
        self::assertSame($original['args'][0]['id'], $seen[0]['id']);
        self::assertSame(1, $seen[0]['redelivery']);
        self::assertIsString($seen[0]['lease']);
    }

    #[Test]
    public function theLeaseIsRemovedOnReturn(): void
    {
        [$original] = $this->send();

        $this->runCronEventThrough($this->lease(), $original);

        self::assertSame(['m'], ConformanceCommandHandler::$handled);
        self::assertSame([], self::cronEvents($this->hook));
    }

    /** Another process takes the lock of the message as soon as the run ends, well or not. */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function theMessageIsFreeForAnotherProcessWhenTheRunEnds(bool $throws): void
    {
        global $wpdb;

        [$original] = $this->send();
        $process = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $process->options = $wpdb->options;
        $another = new WpNamedLock($process, self::GROUP . '_message_' . $original['args'][0]['id']);
        $meanwhile = null;

        $this->runCronEventThrough($this->lease(static function () use ($another, $throws, &$meanwhile): WpMessengerTask {
            $meanwhile = $another->take();

            return $throws ? throw new RuntimeException('died') : (new BusWiring())->task();
        }), $original);

        self::assertFalse($meanwhile, 'it was taken while the message ran');
        self::assertTrue($another->take());
        $another->release();
        self::endConnection($process);
    }

    #[Test]
    public function theLeaseStaysWhenTheRunDies(): void
    {
        [$original] = $this->send();

        try {
            $this->runCronEventThrough($this->lease(static fn (): never => throw new RuntimeException('died')), $original);
        } catch (RuntimeException) {
        }

        $events = self::cronEvents($this->hook);
        self::assertCount(1, $events);
        self::assertSame($original['args'][0]['id'], $events[0]['args'][0]['id']);
        self::assertEqualsWithDelta(time() + WpRedelivery::leaseDelay(0), $events[0]['timestamp'], 2);
    }

    #[Test]
    public function moreTimeMovesTheLeaseAndNeverBringsItCloser(): void
    {
        [$original] = $this->send();
        $wiring = new BusWiring();
        $worker = null;
        $seen = [];
        $wiring->dispatcher->addListener(WorkerStartedEvent::class, static function (WorkerStartedEvent $event) use (&$worker): void {
            $worker = $event->getWorker();
        });
        $wiring->dispatcher->addListener(WorkerMessageReceivedEvent::class, function () use (&$worker, &$seen): void {
            self::assertInstanceOf(Worker::class, $worker);

            foreach ([900, 60, 1800] as $seconds) {
                $worker->keepalive($seconds);
                $seen[] = array_column(self::cronEvents($this->hook), 'timestamp');
            }
        });

        $this->runCronEventThrough($this->lease(static fn (): WpMessengerTask => $wiring->task()), $original);

        self::assertCount(3, $seen);
        self::assertCount(1, $seen[0], 'the lease moved, and there is still one');
        self::assertEqualsWithDelta(time() + 900, $seen[0][0], 3);
        self::assertSame($seen[0], $seen[1]);
        self::assertCount(1, $seen[2]);
        self::assertEqualsWithDelta(time() + 1800, $seen[2][0], 3);
        self::assertSame(['m'], ConformanceCommandHandler::$handled);
        self::assertSame([], self::cronEvents($this->hook), 'and the moved lease goes when the task returns');
    }

    #[Test]
    public function aTaskThatThrowsNeverStopsTheCronRun(): void
    {
        // The failure table refuses the insert: the failure send throws and the
        // task rethrows, which wp-cron.php would not catch.
        $refusing = new class implements TransportInterface {
            public function send(Envelope $envelope): Envelope
            {
                throw new WpTransportException('The failure table refused the message.');
            }

            public function get(): iterable
            {
                return [];
            }

            public function ack(Envelope $envelope): void {}

            public function reject(Envelope $envelope): void {}
        };
        $wiring = new BusWiring(failure: $refusing);
        $logger = new RecordingLogger();
        (new WpActionSchedulerTransport('async', $this->hook, self::GROUP, new CommandSerializer(), false))->send(new Envelope(new ConformanceCommand('doomed', ConformanceCommand::UNRECOVERABLE)));
        $events = self::cronEvents($this->hook);
        usort($events, static fn (array $a, array $b): int => $a['timestamp'] <=> $b['timestamp']);

        $this->runCronEventThrough(new WpCronLease(self::GROUP, static fn (): WpMessengerTask => $wiring->task(), $logger), $events[0]);

        self::assertCount(1, $logger->lines('critical'), 'logged, not thrown: the other due events of the site still run');
        self::assertTrue(WpCronLease::hasPendingLease($this->hook, $events[0]['args'][0]['id']), 'the lease runs the message again');
    }

    #[Test]
    public function aLeasePastTheRedeliveryCapGoesToTheFailureTable(): void
    {
        [$original] = $this->send('dying');
        $wiring = new BusWiring();
        $built = false;
        $lease = new WpCronLease(self::GROUP, static function () use (&$built, $wiring): WpMessengerTask {
            $built = true;

            return $wiring->task();
        }, new RecordingLogger(), static fn (): WpFailureRoute => $wiring->route(), 2);
        // The original ran and died twice: what is left is a lease at redelivery 2.
        wp_unschedule_event($original['timestamp'], $this->hook, $original['args']);
        // With a cap of 2 the lease of the second redelivery still runs.
        $last = ['redelivery' => 2, 'lease' => 'abcd1234'] + $original['args'][0];
        $this->runCronEventThrough($lease, ['timestamp' => $original['timestamp'], 'args' => [$last]]);
        self::assertTrue($built, 'the last redelivery runs, as on Action Scheduler');
        self::assertSame([], $wiring->keptRows());
        foreach (self::cronEvents($this->hook) as $event) {
            wp_unschedule_event($event['timestamp'], $this->hook, $event['args']);
        }

        $built = false;
        $argument = ['redelivery' => 3, 'lease' => 'abcd1235', 'id' => 'other-id'] + $original['args'][0];

        $this->runCronEventThrough($lease, ['timestamp' => $original['timestamp'], 'args' => [$argument]]);

        self::assertFalse($built, 'a lease past the cap does not run the task');
        self::assertSame([], self::cronEvents($this->hook), 'no lease keeps it any more');
        $rows = $wiring->keptRows();
        self::assertCount(1, $rows, 'it reached the failure table');
        self::assertSame('async', $rows[0]['transport']);
        self::assertStringContainsString('after 2 redeliveries', (string) $rows[0]['headers']);
    }

    /**
     * A lease that runs says that the attempt before it was lost: the strategy of
     * the transport counts it, whatever the cap of the plugin says.
     */
    #[Test]
    public function aLostAttemptIsOneOfTheAttemptsOfItsType(): void
    {
        [$original] = $this->send('dying');
        wp_unschedule_event($original['timestamp'], $this->hook, $original['args']);
        $wiring = new BusWiring();
        $ran = 0;
        $lease = static function () use (&$ran, $wiring): WpCronLease {
            // Each run of WP-Cron is another process, which dies in the work.
            return new WpCronLease(self::GROUP, static function () use (&$ran): never {
                ++$ran;

                throw new RuntimeException('The process died.');
            }, new RecordingLogger(), static fn (): WpFailureRoute => $wiring->route(new MultiplierRetryStrategy(1, 60_000, 1, 0, 0.0)));
        };
        $this->runCronEventThrough($lease(), $original);

        for ($turn = 0; $turn < 2; ++$turn) {
            $events = self::cronEvents($this->hook);
            self::assertCount(1, $events);
            wp_unschedule_event($events[0]['timestamp'], $this->hook, $events[0]['args']);
            $this->runCronEventThrough($lease(), $events[0]);
        }

        self::assertSame(2, $ran, 'the original, and the one retry of its type');
        self::assertSame([], self::cronEvents($this->hook));
        self::assertCount(1, $wiring->keptRows());
        self::assertStringContainsString(WpFailureRoute::LAST_LOST, (string) $wiring->keptRows()[0]['headers']);
    }

    #[Test]
    public function theLeaseWaitsWhatTheTypeSaysAndNeverLessThanTheFailurePeriod(): void
    {
        foreach ([[60_000, WpRedelivery::FAILURE_PERIOD], [900_000, 900]] as [$delay, $expected]) {
            wp_unschedule_hook($this->hook);
            [$original] = $this->send('dying');
            $wiring = new BusWiring();
            $lease = new WpCronLease(self::GROUP, static fn (): never => throw new RuntimeException('The process died.'), new RecordingLogger(), static fn (): WpFailureRoute => $wiring->route(new MultiplierRetryStrategy(3, $delay, 1, 0, 0.0)));

            $this->runCronEventThrough($lease, $original);

            $events = self::cronEvents($this->hook);
            self::assertCount(1, $events);
            self::assertEqualsWithDelta(time() + $expected, $events[0]['timestamp'], 5);
        }
    }

    /**
     * The first lease is written with the message: when it runs alone, no attempt began.
     */
    #[Test]
    public function aMessageThatNeverBeganLosesNoAttemptOfItsType(): void
    {
        [$original, $first] = $this->send();
        wp_unschedule_event($original['timestamp'], $this->hook, $original['args']);
        $wiring = new BusWiring();
        // The type has no retry at all.
        $lease = new WpCronLease(self::GROUP, static fn (): WpMessengerTask => $wiring->task(), new RecordingLogger(), static fn (): WpFailureRoute => $wiring->route(new MultiplierRetryStrategy(0)));

        $this->runCronEventThrough($lease, $first);

        self::assertSame(['m'], ConformanceCommandHandler::$handled);
        self::assertSame([], $wiring->keptRows());
    }

    /** The limit of the plugin is for what no strategy counts. */
    #[Test]
    public function theLimitOfThePluginDoesNotEndWhatTheTypeStillTries(): void
    {
        [$original] = $this->send();
        wp_unschedule_hook($this->hook);
        $wiring = new BusWiring();
        $lease = new WpCronLease(self::GROUP, static fn (): WpMessengerTask => $wiring->task(), new RecordingLogger(), static fn (): WpFailureRoute => $wiring->route(new MultiplierRetryStrategy(9, 1_000, 1, 0, 0.0)), 2);

        $this->runCronEventThrough($lease, ['timestamp' => $original['timestamp'], 'args' => [['redelivery' => 7, 'lease' => 'abcd1234'] + $original['args'][0]]]);

        self::assertSame(['m'], ConformanceCommandHandler::$handled);
        self::assertSame([], $wiring->keptRows());
    }

    #[Test]
    #[TestWith(['abcd1234', WpFailureRoute::HELD])]
    #[TestWith([null, WpFailureRoute::HELD_NOT_SEEN])]
    public function theLeaseOfATypeThatHoldsGoesToTheFailureTable(?string $token, string $reason): void
    {
        (new WpActionSchedulerTransport('async', $this->hook, self::GROUP, new CommandSerializer(), false))->send(new Envelope(new HeldCommand('charge')));
        $events = self::cronEvents($this->hook);
        usort($events, static fn (array $a, array $b): int => $a['timestamp'] <=> $b['timestamp']);
        [$original, $lease] = $events;

        // The one that its run wrote, or the one of the message, which nobody ran.
        if ($token !== null) {
            $lease['args'][0]['lease'] = $token;
        }

        // The original left the cron array, and its process died.
        wp_unschedule_event($original['timestamp'], $this->hook, $original['args']);
        $wiring = new BusWiring();
        $logger = new RecordingLogger();

        $this->runCronEventThrough(new WpCronLease(self::GROUP, static fn (): never => throw new RuntimeException('It must not run.'), $logger, static fn (): WpFailureRoute => $wiring->route()), $lease);

        self::assertSame([], $logger->lines('critical'));
        self::assertSame([], self::cronEvents($this->hook));
        $rows = $wiring->keptRows();
        self::assertCount(1, $rows);
        self::assertStringContainsString($reason, (string) $rows[0]['headers']);
    }

    #[Test]
    public function aLostDeliveryOfATypeThatDeclaresNothingIsToldOncePerType(): void
    {
        $wiring = new BusWiring();
        $route = $wiring->route();
        $argument = $wiring->argument(new Envelope(new ConformanceCommand('m')));

        self::assertFalse($route->holdsWhenLost('async', $argument));
        self::assertFalse($route->holdsWhenLost('async', $argument));
        self::assertFalse($route->holdsWhenLost('async', ['body' => '{', 'headers' => []]));

        self::assertCount(1, $wiring->logger->lines('warning'));
        self::assertFalse((new BusWiring())->route()->holdsWhenLost('async', $argument, false));
        self::assertTrue($route->holdsWhenLost('async', $wiring->argument(new Envelope(new HeldCommand('charge')))));
        self::assertCount(1, $wiring->logger->lines('warning'));
    }

    #[Test]
    public function aLateCronRunsTheMessageOnce(): void
    {
        [$original, $sendLease] = $this->send();
        $lease = $this->lease();

        // wp-cron.php walks a copy of the due events: both run in the same request.
        $this->runCronEventThrough($lease, $original);
        $this->runCronEventThrough($lease, $sendLease);

        self::assertSame(['m'], ConformanceCommandHandler::$handled, 'once per id and process');
    }

    #[Test]
    public function aLeaseRunThatDiesKeepsTheMessage(): void
    {
        [, $sendLease] = $this->send();
        wp_unschedule_hook($this->hook);

        try {
            $this->runCronEventThrough($this->lease(static fn (): never => throw new RuntimeException('died again')), $sendLease);
        } catch (RuntimeException) {
        }

        $events = self::cronEvents($this->hook);
        self::assertCount(1, $events, 'the lease run left the next lease');
        self::assertSame(2, $events[0]['args'][0]['redelivery']);
    }

    #[Test]
    public function aFailedBootWithAPendingLeaseSchedulesNoCopy(): void
    {
        [$original] = $this->send();
        wp_unschedule_event($original['timestamp'], $this->hook, $original['args']);

        WpCronLease::rescheduleAfterFailedBoot(self::GROUP, $original['args'][0]);

        self::assertCount(1, self::cronEvents($this->hook), 'the lease of send() is the redelivery; no copy');
    }

    #[Test]
    public function aWpCronMessageAfterActionSchedulerLoadsRunsOnce(): void
    {
        $this->bootPlugin();
        [$original, $sendLease] = $this->send('loaded');

        // Action Scheduler is loaded now; the argument's origin picks the lease.
        self::runCronEvent($original['timestamp'], $this->hook, $original['args']);
        self::runCronEvent($sendLease['timestamp'], $this->hook, $sendLease['args']);

        self::assertSame(['loaded'], ConformanceCommandHandler::$handled);
        self::assertSame([], self::actions(), 'nothing went to Action Scheduler');
        self::assertSame([], self::cronEvents($this->hook));
    }

    #[Test]
    public function aLeaseSchedulingErrorRunsNoTaskAndLogsCritical(): void
    {
        [$original] = $this->send();
        $logger = new RecordingLogger();
        $built = false;
        $lease = new WpCronLease(self::GROUP, static function () use (&$built): WpMessengerTask {
            $built = true;

            return (new BusWiring())->task();
        }, $logger);
        $refuse = static fn (): WP_Error => new WP_Error('refused', 'no');

        add_filter('pre_schedule_event', $refuse);

        try {
            $this->runCronEventThrough($lease, $original);
        } finally {
            remove_filter('pre_schedule_event', $refuse);
        }

        self::assertFalse($built, 'the task did not run');
        self::assertCount(1, $logger->lines('critical'));
        self::assertTrue(WpCronLease::hasPendingLease($this->hook, $original['args'][0]['id']), 'the lease of send() still keeps the message');
    }

    /**
     * Sends one message on the fallback.
     *
     * @return array{array{timestamp: int, args: list<mixed>}, array{timestamp: int, args: list<mixed>}} the message and the lease of send()
     */
    private function send(string $value = 'm'): array
    {
        (new WpActionSchedulerTransport('async', $this->hook, self::GROUP, new CommandSerializer(), false))->send(new Envelope(new ConformanceCommand($value)));
        $events = self::cronEvents($this->hook);
        usort($events, static fn (array $a, array $b): int => $a['timestamp'] <=> $b['timestamp']);

        return [$events[0], $events[1]];
    }

    /**
     * @param null|Closure(): WpMessengerTask $task
     */
    private function lease(?Closure $task = null): WpCronLease
    {
        $wiring = new BusWiring();

        return new WpCronLease(self::GROUP, $task ?? static fn (): WpMessengerTask => $wiring->task(), new RecordingLogger());
    }

    /**
     * What wp-cron.php does, with the lease as the hook's callback.
     *
     * @param array{timestamp: int, args: list<mixed>} $event
     */
    private function runCronEventThrough(WpCronLease $lease, array $event): void
    {
        wp_unschedule_event($event['timestamp'], WpMessengerHooks::hookFor(self::GROUP), $event['args']);
        $lease($event['args'][0]);
    }
}
