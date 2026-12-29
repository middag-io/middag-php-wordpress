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
use DateTimeImmutable;
use DateTimeZone;
use Middag\Framework\Bus\Schedule\RecurrenceKind;
use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use Middag\WordPress\Bus\WpRecurringProjection;
use Middag\WordPress\Bus\WpRecurringScheduler;
use Middag\WordPress\Bus\WpRecurringTurn;
use Middag\WordPress\Bus\WpScheduledCommand;
use Middag\WordPress\Database\WpNamedLock;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use Middag\WordPress\Tests\Bus\Fixture\Recurring\PruneCommand;
use Middag\WordPress\Tests\Integration\Bus\Fixture\QueueFixtureKernel;
use Middag\WordPress\Tests\Integration\EndsAConnection;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use wpdb;

/**
 * WP-010, rules 28 and 29, against the real Action Scheduler and WP-Cron.
 *
 * @internal
 */
final class WpRecurringSchedulerIntegrationTest extends MessengerIntegrationTestCase
{
    use EndsAConnection;

    private RecordingLogger $logger;

    /** @var list<object> */
    private array $dispatched = [];

    /** @var list<int> the current user at each dispatch */
    private array $dispatchedAs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->logger = new RecordingLogger();
    }

    protected function tearDown(): void
    {
        WpRecurringScheduler::clear(self::GROUP);
        parent::tearDown();
    }

    #[Test]
    public function reconcileWritesThePlan(): void
    {
        $scheduler = $this->scheduler($this->cron(), $this->chain(), $this->interval());
        [$cron, $chain, $interval] = $scheduler->plan();

        $scheduler->register();
        $scheduler->reconcile();

        self::assertTrue(as_has_scheduled_action($cron->hook, [$cron->fingerprint], self::GROUP), 'the cron expression is an Action Scheduler cron action');
        self::assertTrue(as_has_scheduled_action($chain->hook, [$chain->fingerprint], self::GROUP), 'the calendar frequency is one pending single action');
        self::assertSame((string) $interval->intervalKey, wp_get_schedule($interval->hook, [$interval->fingerprint]), 'the fixed frequency is a WP-Cron event on its interval');
        self::assertSame(['fingerprint' => sha1(implode('|', [$cron->fingerprint, $chain->fingerprint, $interval->fingerprint])), 'hooks' => [$cron->hook, $chain->hook, $interval->hook]], get_option(self::GROUP . WpRecurringScheduler::STATE_SUFFIX));
    }

    #[Test]
    public function reconcileSkipsWhenUnchanged(): void
    {
        $scheduler = $this->scheduler($this->cron(), $this->interval());
        $scheduler->register();
        $scheduler->reconcile();

        $actions = self::actions();
        $next = wp_next_scheduled($scheduler->plan()[1]->hook, [$scheduler->plan()[1]->fingerprint]);

        $scheduler->reconcile();

        self::assertSame($actions, self::actions(), 'nothing rescheduled');
        self::assertSame($next, wp_next_scheduled($scheduler->plan()[1]->hook, [$scheduler->plan()[1]->fingerprint]));
    }

    #[Test]
    public function aVanishedActionIsRescheduled(): void
    {
        $scheduler = $this->scheduler($this->cron(), $this->interval());
        $scheduler->register();
        $scheduler->reconcile();
        [$cron, $interval] = $scheduler->plan();

        // Action Scheduler stopped a recurring action that kept failing; a site owner deleted an event.
        as_unschedule_all_actions($cron->hook, [$cron->fingerprint], self::GROUP);
        wp_clear_scheduled_hook($interval->hook, [$interval->fingerprint]);
        $scheduler->reconcile();

        self::assertTrue(as_has_scheduled_action($cron->hook, null, self::GROUP));
        self::assertNotFalse(wp_next_scheduled($interval->hook, [$interval->fingerprint]));
    }

    /**
     * Somebody moved the event to another interval, and an action to another
     * time. A new command in the plugin writes only what is new.
     */
    #[Test]
    public function aNewCommandLeavesWhatWasMovedByHandAsItIs(): void
    {
        $before = $this->scheduler($this->interval(), $this->chain());
        $before->register();
        $before->reconcile();
        [$interval, $chain] = $before->plan();

        wp_clear_scheduled_hook($interval->hook, [$interval->fingerprint]);
        wp_schedule_event(time() + 60, 'daily', $interval->hook, [$interval->fingerprint]);
        as_unschedule_all_actions($chain->hook, [$chain->fingerprint], self::GROUP);
        $moved = as_schedule_single_action(time() + 120, $chain->hook, [$chain->fingerprint], self::GROUP);

        $after = $this->scheduler($this->interval(), $this->chain(), $this->cron());
        $after->register();
        $after->reconcile();

        self::assertSame('daily', wp_get_schedule($interval->hook, [$interval->fingerprint]));
        self::assertSame([$moved], array_values(array_map(intval(...), as_get_scheduled_actions(['hook' => $chain->hook, 'group' => self::GROUP, 'status' => 'pending'], 'ids'))));
        self::assertTrue(as_has_scheduled_action($after->plan()[2]->hook, null, self::GROUP), 'the new command is scheduled');
    }

    #[Test]
    public function anHourInTheZoneOfTheApplicationRunsAtThatHourThere(): void
    {
        $scheduler = $this->scheduler(new RecurringCommandDeclaration(PruneCommand::class, 'default', RecurrenceKind::Cron, cron: '0 3 * * *', timezone: 'America/Sao_Paulo'));
        [$command] = $scheduler->plan();
        $scheduler->reconcile();
        $hour = static function () use ($command): string {
            [$id] = array_values(as_get_scheduled_actions(['hook' => $command->hook, 'group' => self::GROUP, 'status' => 'pending'], 'ids'));

            return (new DateTimeImmutable('@' . ActionScheduler::store()->get_date((string) $id)->getTimestamp()))->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('H:i');
        };

        self::assertSame('03:00', $hour());

        as_unschedule_all_actions($command->hook, [$command->fingerprint], self::GROUP);
        $scheduler->tick($command->fingerprint);

        self::assertSame('03:00', $hour(), 'the run schedules the next one');
        self::assertCount(1, $this->dispatched);
    }

    #[Test]
    public function reconcileRemovesStaleHooks(): void
    {
        $old = $this->scheduler($this->cron(), $this->interval());
        $old->register();
        $old->reconcile();
        [$removedCron, $removedInterval] = $old->plan();

        $new = $this->scheduler($this->chain());
        $new->register();
        $new->reconcile();

        self::assertFalse(as_has_scheduled_action($removedCron->hook, null, self::GROUP));
        self::assertFalse(wp_next_scheduled($removedInterval->hook, [$removedInterval->fingerprint]));
        self::assertTrue(as_has_scheduled_action($new->plan()[0]->hook, null, self::GROUP));
    }

    #[Test]
    public function aChainTickSchedulesTheNextRunFirst(): void
    {
        $scheduler = $this->scheduler($this->chain());
        [$chain] = $scheduler->plan();

        $scheduler->tick($chain->fingerprint);

        [$next] = self::actions();
        self::assertSame($chain->hook, ActionScheduler::store()->fetch_action((string) $next)->get_hook());
        self::assertGreaterThan(time() + 27 * 86400, ActionScheduler::store()->get_date((string) $next)->getTimestamp(), 'the next month');
        self::assertCount(1, $this->dispatched);
    }

    #[Test]
    public function aTickIsSkippedWhileTheRunBeforeItStillGoes(): void
    {
        global $wpdb;

        $scheduler = $this->scheduler($this->chain(), $this->interval());
        [$chain, $interval] = $scheduler->plan();
        // Another process, with its own connection, is in the middle of a run.
        $process = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $process->set_prefix($wpdb->prefix);
        self::assertTrue((new WpNamedLock($process, self::GROUP . WpRecurringScheduler::INFIX . $chain->fingerprint))->take());

        $scheduler->tick($chain->fingerprint);
        self::assertSame([], $this->dispatched);
        self::assertCount(1, $this->logger->lines('warning'));
        self::assertCount(1, self::actions(), 'the next run of the chain is scheduled all the same');

        $scheduler->tick($interval->fingerprint);
        self::assertCount(1, $this->dispatched, 'each schedule has its own turn');

        // The process dies: the server frees the turn, and nothing expires.
        self::endConnection($process);
        $scheduler->tick($chain->fingerprint);
        self::assertCount(2, $this->dispatched);
        $scheduler->tick($chain->fingerprint);
        self::assertCount(3, $this->dispatched, 'the turn was given back');
    }

    #[Test]
    public function aTickRunsWithNoUserWhoeverLoadedTheRunnerRequest(): void
    {
        $scheduler = $this->scheduler($this->interval());
        [$interval] = $scheduler->plan();
        // The async-request runner and ALTERNATE_WP_CRON carry the cookies of the admin who loaded the page.
        wp_set_current_user(1);

        $scheduler->tick($interval->fingerprint);

        self::assertSame([0], $this->dispatchedAs, 'a recurring command is a system callback: an inline handler sees no user');
        self::assertSame(1, get_current_user_id(), 'the user of the request is restored');
    }

    #[Test]
    public function clearDeletesTheStateOption(): void
    {
        $scheduler = $this->scheduler($this->cron(), $this->interval());
        $scheduler->register();
        $scheduler->reconcile();
        [$cron, $interval] = $scheduler->plan();

        WpRecurringScheduler::clear(self::GROUP);

        self::assertFalse(get_option(self::GROUP . WpRecurringScheduler::STATE_SUFFIX));
        self::assertFalse(as_has_scheduled_action($cron->hook, null, self::GROUP));
        self::assertFalse(wp_next_scheduled($interval->hook, [$interval->fingerprint]));
        self::assertFalse(wp_next_scheduled(self::GROUP . WpRecurringScheduler::INFIX . WpRecurringScheduler::RECONCILE));
    }

    #[Test]
    public function reactivationWritesThePlanAgain(): void
    {
        $scheduler = $this->scheduler($this->interval());
        $scheduler->register();
        $scheduler->reconcile();
        [$interval] = $scheduler->plan();

        QueueFixtureKernel::deactivate();
        self::assertFalse(wp_next_scheduled($interval->hook, [$interval->fingerprint]));

        QueueFixtureKernel::activate();
        $scheduler->register();
        do_action(self::GROUP . WpRecurringScheduler::INFIX . WpRecurringScheduler::RECONCILE);

        self::assertNotFalse(wp_next_scheduled($interval->hook, [$interval->fingerprint]));
    }

    private function scheduler(RecurringCommandDeclaration ...$declarations): WpRecurringScheduler
    {
        $catalog = new RecurringCommandCatalog(array_values($declarations));
        $plan = WpRecurringProjection::plan($catalog, self::GROUP);
        $dispatched = &$this->dispatched;
        $dispatchedAs = &$this->dispatchedAs;
        $bus = new class($dispatched, $dispatchedAs) implements MessageBusInterface {
            /**
             * @param list<object> $dispatched
             * @param list<int>    $dispatchedAs
             */
            public function __construct(private array &$dispatched, private array &$dispatchedAs) {}

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->dispatched[] = $message;
                $this->dispatchedAs[] = get_current_user_id();

                return new Envelope($message);
            }
        };

        return new WpRecurringScheduler(
            self::GROUP,
            array_map(static fn (WpScheduledCommand $command): array => $command->toArray(), $plan),
            static fn (): RecurringCommandCatalog => $catalog,
            static fn (): MessageBusInterface => $bus,
            $this->logger,
            new WpRecurringTurn(self::GROUP),
        );
    }

    private function cron(): RecurringCommandDeclaration
    {
        return new RecurringCommandDeclaration(PruneCommand::class, 'default', RecurrenceKind::Cron, cron: '0 3 * * *');
    }

    private function chain(): RecurringCommandDeclaration
    {
        return new RecurringCommandDeclaration(PruneCommand::class, 'default', RecurrenceKind::Frequency, frequency: 'P1M');
    }

    private function interval(): RecurringCommandDeclaration
    {
        return new RecurringCommandDeclaration(PruneCommand::class, 'default', RecurrenceKind::Frequency, frequency: 600);
    }
}
