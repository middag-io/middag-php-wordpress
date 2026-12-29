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
use ActionScheduler_LogEntry;
use ActionScheduler_QueueCleaner;
use ArrayObject;
use Closure;
use Exception;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Conformance\ConformanceCommand;
use Middag\Framework\Bus\Conformance\ConformanceCommandHandler;
use Middag\Framework\Bus\Context\FirstDispatchStamp;
use Middag\WordPress\Bus\MessengerConsole;
use Middag\WordPress\Bus\WpActionSchedulerTransport;
use Middag\WordPress\Bus\WpCronLease;
use Middag\WordPress\Bus\WpFailureRoute;
use Middag\WordPress\Bus\WpFailureTransport;
use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Bus\WpRedelivery;
use Middag\WordPress\Support\ActionSchedulerSupport;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use Middag\WordPress\Tests\Integration\Bus\Fixture\HeldCommand;
use Middag\WordPress\Tests\Integration\Bus\Fixture\LongWorkCommand;
use Middag\WordPress\Tests\Integration\Bus\Fixture\QueueFixtureKernel;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Worker;

/**
 * WP-010, rules 12 to 14, against the real Action Scheduler and WP-Cron.
 *
 * @internal
 */
final class WpRedeliveryTest extends MessengerIntegrationTestCase
{
    #[Test]
    public function redeliversAFailedExecution(): void
    {
        $this->bootPlugin();
        // A plumbing failure: the failure table is gone, so the failure send
        // throws, the task rethrows and Action Scheduler marks the action failed.
        $GLOBALS['wpdb']->query('DROP TABLE ' . $GLOBALS['wpdb']->prefix . QueueFixtureKernel::FAILURE_TABLE);
        $GLOBALS['wpdb']->suppress_errors(true);
        $this->bus()->dispatch(new ConformanceCommand('doomed', ConformanceCommand::UNRECOVERABLE));
        [$action] = self::actions();
        $original = self::argumentOf($action);

        self::runAction($action);
        $GLOBALS['wpdb']->suppress_errors(false);

        self::assertSame([], self::actions('failed'), 'the failed action is retired');
        self::assertSame([$action], self::actions('canceled'));
        [$copy] = self::actions();
        $argument = self::argumentOf($copy);
        self::assertSame(1, $argument['redelivery']);
        self::assertSame($original['body'], $argument['body']);
        self::assertSame($original['headers'], array_diff_key($argument['headers'], ['X-Message-Stamp-redelivery' => true]));
        self::assertSame(1, RedeliveryStamp::getRetryCountFromEnvelope((new CommandSerializer())->decode($argument)), 'a lost delivery is a failed attempt of its type');
        self::assertSame($original['id'], $argument['id']);
    }

    #[Test]
    public function aLostDeliveryHasTheAttemptsOfItsTypeAndNoMore(): void
    {
        $this->bootPlugin();
        $action = $this->failedAction();

        // A message that kills the process every time. Its transport declares one
        // retry, after 45 seconds.
        do_action('action_scheduler_unexpected_shutdown', $action, ['type' => E_ERROR, 'message' => 'fatal', 'file' => __FILE__, 'line' => __LINE__]);
        [$copy] = self::actions();
        self::assertSame(1, self::argumentOf($copy)['redelivery']);
        self::assertEqualsWithDelta(time() + 45, (int) ActionScheduler::store()->fetch_action((string) $copy)->get_schedule()->get_date()?->getTimestamp(), 5);
        ActionSchedulerSupport::log($copy, WpRedelivery::NOTE_STARTED);
        ActionScheduler::store()->mark_failure((string) $copy);

        do_action('action_scheduler_unexpected_shutdown', $copy, ['type' => E_ERROR, 'message' => 'fatal', 'file' => __FILE__, 'line' => __LINE__]);

        self::assertSame([], self::actions(), 'the type has no other attempt');
        self::assertSame([], self::actions('failed'), 'the failed action is retired');
        self::assertCount(2, self::actions('canceled'), 'the original and its copy, with their logs');

        $failure = new WpFailureTransport($GLOBALS['wpdb'], QueueFixtureKernel::FAILURE_TABLE, new CommandSerializer(), new RecordingLogger());
        $kept = [...$failure->all()];
        self::assertCount(1, $kept, 'the message reached the failure table');
        self::assertSame('failed', $kept[0]->getMessage()->value);
        self::assertSame('async', $kept[0]->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName());
        self::assertSame(WpFailureRoute::LAST_LOST, $kept[0]->last(ErrorDetailsStamp::class)?->getExceptionMessage());
    }

    /**
     * No retry strategy counts what does not decode: the number of redeliveries does.
     */
    #[Test]
    public function anUndecodableDeliveryPastTheRedeliveryCapGoesToTheFailureTable(): void
    {
        $this->bootPlugin();
        $action = $this->failedAction();
        $argument = ['redelivery' => WpRedelivery::DEFAULT_MAX_REDELIVERIES, 'body' => '{'] + self::argumentOf($action);
        $GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare('UPDATE ' . $GLOBALS['wpdb']->prefix . 'actionscheduler_actions SET extended_args = %s WHERE action_id = %d', wp_json_encode([$argument]), $action));

        do_action('action_scheduler_failed_execution', $action, new Exception('x'), 'integration');

        self::assertSame([], self::actions(), 'no copy past the cap');
        self::assertSame('1', $GLOBALS['wpdb']->get_var('SELECT COUNT(id) FROM ' . $GLOBALS['wpdb']->prefix . QueueFixtureKernel::FAILURE_TABLE));
    }

    #[Test]
    public function theRunOfAnActionSaysThatItBeganBeforeTheWork(): void
    {
        $this->bootPlugin();
        $this->bus()->dispatch(new ConformanceCommand('x'));
        [$action] = self::actions();
        $seen = $this->whileItRuns(fn (): array => $this->logsOf($action));

        self::runAction($action);

        self::assertContains(WpRedelivery::NOTE_STARTED, $seen[0]);
    }

    /**
     * Action Scheduler fails an action that found no callback, because the plugin
     * was inactive: no work began, so its type loses no attempt.
     */
    #[Test]
    public function anActionThatNeverBeganIsNotAnAttemptOfItsType(): void
    {
        $this->bootPlugin();
        $action = $this->withRetries($this->neverBegun(new ConformanceCommand('m')), 1);

        do_action('action_scheduler_failed_execution', $action, new Exception('x'), 'integration');

        self::assertSame([], $this->failures(), 'its only retry is spent, and this was not another one');
        [$copy] = self::actions();
        self::assertSame(1, RedeliveryStamp::getRetryCountFromEnvelope((new CommandSerializer())->decode(self::argumentOf($copy))));
        self::assertEqualsWithDelta(time() + WpRedelivery::delay(0), (int) ActionScheduler::store()->fetch_action((string) $copy)->get_schedule()->get_date()?->getTimestamp(), 5);
    }

    #[Test]
    public function anActionThatNeverBeganOfATypeThatHoldsDoesNotSayThatItMayHaveRun(): void
    {
        $this->bootPlugin();
        $action = $this->neverBegun(new HeldCommand('charge'));

        do_action('action_scheduler_failed_execution', $action, new Exception('x'), 'integration');

        self::assertSame([], self::actions());
        self::assertSame(WpFailureRoute::HELD_NOT_SEEN, $this->failures()[0]->last(ErrorDetailsStamp::class)?->getExceptionMessage());
    }

    /** The limit of the plugin is for what no strategy counts. */
    #[Test]
    public function theLimitOfThePluginDoesNotEndWhatTheTypeStillTries(): void
    {
        $this->bootPlugin();
        $action = $this->failedAction();
        $this->rewrite($action, ['redelivery' => WpRedelivery::DEFAULT_MAX_REDELIVERIES] + self::argumentOf($action));

        do_action('action_scheduler_failed_execution', $action, new Exception('x'), 'integration');

        self::assertCount(1, self::actions());
        self::assertSame([], $this->failures());
    }

    #[Test]
    public function theRetiredOriginalKeepsItsLogsAndNamesItsCopy(): void
    {
        $this->bootPlugin();
        $action = $this->failedAction();
        ActionScheduler::logger()->log((string) $action, 'action failed via integration: boom');

        do_action('action_scheduler_failed_execution', $action, new Exception('boom'), 'integration');

        [$copy] = self::actions();
        self::assertSame([$action], self::actions('canceled'), 'retired, never deleted');
        $messages = array_map(static fn (ActionScheduler_LogEntry $entry): string => $entry->get_message(), ActionScheduler::logger()->get_logs((string) $action));
        self::assertContains('action failed via integration: boom', $messages, 'why it failed stays on the screen of Action Scheduler');
        self::assertContains(sprintf('Redelivered as action %d (redelivery 1).', $copy), $messages);
        self::assertSame($action, self::argumentOf($copy)[WpRedelivery::SUPERSEDES]);
    }

    #[Test]
    public function aTimedOutRunThatGoesOnCompletesAndItsCopyIsSkipped(): void
    {
        $this->bootPlugin();
        $action = $this->failedAction();
        do_action('action_scheduler_failed_action', $action, 300);
        [$copy] = self::actions();

        // The run Action Scheduler marked failed past its failure period goes on and completes.
        ActionScheduler::store()->mark_complete((string) $action);
        self::runAction($copy);

        self::assertSame([], ConformanceCommandHandler::$handled, 'the message runs once, in the run that went on');
        self::assertContains($copy, self::actions('complete'));
    }

    #[Test]
    public function aCopyOfAnOriginalThatNeverCompletedRuns(): void
    {
        $this->bootPlugin();
        $action = $this->failedAction();
        do_action('action_scheduler_failed_action', $action, 300);
        [$copy] = self::actions();

        self::runAction($copy);

        self::assertSame(['failed'], ConformanceCommandHandler::$handled);
    }

    #[Test]
    public function aCopyAboveWhatActionSchedulerStoresGoesToTheFailureTable(): void
    {
        $this->bootPlugin();
        $this->bus()->dispatch(new ConformanceCommand('big'));
        [$sent] = self::actions();
        $argument = self::argumentOf($sent);
        ActionScheduler::store()->delete_action((string) $sent);
        // An argument written before the transport kept room for the copy: it fits, its copy does not.
        $argument['headers']['X-Pad'] = '';
        $argument['headers']['X-Pad'] = str_repeat('p', WpActionSchedulerTransport::MAX_ARGUMENT_LENGTH - 5 - \strlen((string) wp_json_encode([$argument])));
        self::assertSame(WpActionSchedulerTransport::MAX_ARGUMENT_LENGTH - 5, \strlen((string) wp_json_encode([$argument])));
        $action = as_schedule_single_action(time(), WpMessengerHooks::hookFor(self::GROUP), [$argument], self::GROUP);
        ActionScheduler::store()->mark_failure((string) $action);

        do_action('action_scheduler_failed_execution', $action, new Exception('x'), 'integration');

        self::assertSame([], self::actions(), 'no copy that Action Scheduler would refuse');
        self::assertSame([$action], self::actions('canceled'));
        self::assertSame([], self::actions('failed'), 'never released for a reconcile that would fail again');
        $kept = [...(new WpFailureTransport($GLOBALS['wpdb'], QueueFixtureKernel::FAILURE_TABLE, new CommandSerializer(), new RecordingLogger()))->all()];
        self::assertCount(1, $kept);
        self::assertStringContainsString('above the 8000 characters', (string) $kept[0]->last(ErrorDetailsStamp::class)?->getExceptionMessage());
    }

    #[Test]
    public function redeliversAFatalError(): void
    {
        $this->bootPlugin();
        $action = $this->failedAction();

        do_action('action_scheduler_unexpected_shutdown', $action, ['type' => E_ERROR, 'message' => 'fatal', 'file' => __FILE__, 'line' => __LINE__]);

        self::assertSame([], self::actions('failed'));
        self::assertSame(1, self::argumentOf(self::actions()[0])['redelivery']);
    }

    #[Test]
    public function redeliversATimedOutAction(): void
    {
        $this->bootPlugin();
        $action = $this->failedAction();

        do_action('action_scheduler_failed_action', $action, 300);

        self::assertSame([], self::actions('failed'));
        self::assertSame(1, self::argumentOf(self::actions()[0])['redelivery']);
    }

    #[Test]
    public function atLeastOnceAfterTheFailurePeriod(): void
    {
        $this->bootPlugin();
        $this->bus()->dispatch(new ConformanceCommand('slow'));
        [$action] = self::actions();
        ActionScheduler::store()->log_execution((string) $action);
        $GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare('UPDATE ' . $GLOBALS['wpdb']->prefix . 'actionscheduler_actions SET last_attempt_gmt = %s, last_attempt_local = %s WHERE action_id = %d', '2000-01-01 00:00:00', '2000-01-01 00:00:00', $action));

        // Action Scheduler's cleaner marks a run older than the failure period failed.
        (new ActionScheduler_QueueCleaner(ActionScheduler::store()))->mark_failures(300);

        [$copy] = self::actions();
        self::assertSame(1, self::argumentOf($copy)['redelivery'], 'a run past the failure period is redelivered while it may still run: at least once');
    }

    #[Test]
    public function workThatAsksForMoreTimeIsNotRedeliveredMeanwhile(): void
    {
        $this->bootPlugin();
        $this->bus()->dispatch(new ConformanceCommand('long'));
        [$action] = self::actions();
        $seen = $this->whileItRuns(function (Worker $worker) use ($action): array {
            // Six minutes of work, then the cleaner of another process.
            $this->dateLastAttempt($action, time() - 360);
            $worker->keepalive(900);
            $asked = $this->lastAttempt($action);
            $worker->keepalive(60);
            $shorter = $this->lastAttempt($action);
            (new ActionScheduler_QueueCleaner(ActionScheduler::store()))->mark_failures(300);

            return [$asked, $shorter, self::actions()];
        });

        self::runAction($action);

        self::assertCount(1, $seen);
        [$asked, $shorter, $copies] = $seen[0];
        self::assertEqualsWithDelta(time() + 900, $asked, 3);
        self::assertSame($asked, $shorter, 'a shorter request never brings the end closer');
        self::assertSame([], $copies, 'no copy while the time asked for lasts');
        self::assertSame([$action], self::actions('complete'));
        self::assertSame(['long'], ConformanceCommandHandler::$handled);
    }

    #[Test]
    public function aHandlerKeepsItsMessageThroughTheServiceOfTheFramework(): void
    {
        $this->bootPlugin();
        $this->bus()->dispatch(new LongWorkCommand(900));
        [$action] = self::actions();
        $seen = [];
        $GLOBALS['__long_work_then'] = function () use ($action, &$seen): void {
            $seen[] = $this->lastAttempt($action);
            (new ActionScheduler_QueueCleaner(ActionScheduler::store()))->mark_failures(300);
            $seen[] = self::actions();
        };

        try {
            self::runAction($action);
        } finally {
            unset($GLOBALS['__long_work_then']);
        }

        self::assertCount(2, $seen);
        self::assertEqualsWithDelta(time() + 900, $seen[0], 3);
        self::assertSame([], $seen[1]);
        self::assertSame([$action], self::actions('complete'));
    }

    #[Test]
    public function aTypeThatTheApplicationHoldsWaitsForAPerson(): void
    {
        $this->bootPlugin();
        $this->bus()->dispatch(new LongWorkCommand(900));
        [$action] = self::actions();
        ActionScheduler::store()->mark_failure((string) $action);

        do_action('action_scheduler_failed_execution', $action, new Exception('x'), 'integration');

        self::assertSame([], self::actions(), 'no copy');
        self::assertCount(1, $this->failures());
    }

    #[Test]
    public function workPastItsTotalTimeDoesNotStart(): void
    {
        $this->bootPlugin();
        $this->bus()->dispatch(new ConformanceCommand('old'), [new FirstDispatchStamp(time() - 259_200)]);
        [$action] = self::actions();

        self::runAction($action);

        self::assertSame([], ConformanceCommandHandler::$handled);
        self::assertSame([], self::actions(), 'and it is not tried again');
        $kept = $this->failures();
        self::assertCount(1, $kept);
        self::assertStringContainsString('DeliveryDeadline', (string) $kept[0]->last(ErrorDetailsStamp::class)?->getExceptionClass());
    }

    #[Test]
    public function moreTimeAskedTooLateIsLoggedAndTheMessageMayRunTwice(): void
    {
        $this->bootPlugin();
        $this->bus()->dispatch(new ConformanceCommand('late'));
        [$action] = self::actions();
        $this->whileItRuns(function (Worker $worker) use ($action): array {
            $this->dateLastAttempt($action, time() - 360);
            (new ActionScheduler_QueueCleaner(ActionScheduler::store()))->mark_failures(300);
            $worker->keepalive(900);

            return [];
        });

        self::runAction($action);

        self::assertCount(1, self::actions(), 'the copy was made before the work asked');
        self::assertSame(['late'], ConformanceCommandHandler::$handled);
    }

    #[Test]
    public function aLostDeliveryOfATypeThatHoldsWaitsForAPerson(): void
    {
        $this->bootPlugin();
        $this->bus()->dispatch(new HeldCommand('charge'));
        [$action] = self::actions();
        ActionSchedulerSupport::log($action, WpRedelivery::NOTE_STARTED);
        ActionScheduler::store()->mark_failure((string) $action);

        do_action('action_scheduler_unexpected_shutdown', $action, ['type' => E_ERROR, 'message' => 'fatal', 'file' => __FILE__, 'line' => __LINE__]);
        do_action('action_scheduler_failed_action', $action, 300);

        self::assertSame([], self::actions(), 'it never runs again by itself');
        self::assertSame([$action], self::actions('canceled'));
        $failure = new WpFailureTransport($GLOBALS['wpdb'], QueueFixtureKernel::FAILURE_TABLE, new CommandSerializer(), new RecordingLogger());
        $kept = [...$failure->all()];
        self::assertCount(1, $kept);
        self::assertInstanceOf(HeldCommand::class, $kept[0]->getMessage());
        self::assertSame(WpFailureRoute::HELD, $kept[0]->last(ErrorDetailsStamp::class)?->getExceptionMessage());
    }

    /**
     * Past the total time of its type (3 days), the message no longer starts by
     * itself, and the person who looked at it still runs it.
     */
    #[Test]
    public function aHeldMessageRunsWhenAPersonRepeatsItAlsoPastItsTotalTime(): void
    {
        $this->bootPlugin();
        $this->bus()->dispatch(new LongWorkCommand(7200), [new FirstDispatchStamp(time() - 4 * 86_400)]);
        [$action] = self::actions();
        ActionScheduler::store()->mark_failure((string) $action);
        do_action('action_scheduler_failed_action', $action, 300);
        self::assertSame([], self::actions());

        $table = $GLOBALS['wpdb']->prefix . QueueFixtureKernel::FAILURE_TABLE;
        $held = [];
        $GLOBALS['__long_work_then'] = static function () use (&$held, $table): void {
            $held[] = (int) $GLOBALS['wpdb']->get_var('SELECT claimed_until FROM ' . $table) - time();
        };

        try {
            $console = QueueFixtureKernel::get(MessengerConsole::class);
            self::assertInstanceOf(MessengerConsole::class, $console);
            $output = new BufferedOutput();
            self::assertSame(0, $console->run(['retry', '--force'], $output), $output->fetch());
        } finally {
            unset($GLOBALS['__long_work_then']);
        }

        self::assertCount(1, $held, 'it ran once');
        self::assertEqualsWithDelta(7200, $held[0], 5, 'and kept its message for the time that the work asked for');
        self::assertSame(0, (int) $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM ' . $table));
    }

    #[Test]
    public function retiresTheFailedActionOnce(): void
    {
        $this->bootPlugin();
        $action = $this->failedAction();

        do_action('action_scheduler_failed_execution', $action, new Exception('x'), 'integration');
        do_action('action_scheduler_failed_action', $action, 300);
        do_action('action_scheduler_unexpected_shutdown', $action, ['type' => E_ERROR, 'message' => 'x', 'file' => __FILE__, 'line' => __LINE__]);

        self::assertCount(1, self::actions(), 'one copy, however many hooks report the same failure');
    }

    #[Test]
    public function aRetiredOriginalThatFailsAgainIsNotCopiedTwice(): void
    {
        $this->bootPlugin();
        $action = $this->failedAction();
        do_action('action_scheduler_failed_action', $action, 300);
        [$copy] = self::actions();

        // Action Scheduler marks the retired original failed again: a fatal
        // error past max_execution_time, or a rethrow reported late.
        ActionScheduler::store()->mark_failure((string) $action);
        do_action('action_scheduler_unexpected_shutdown', $action, ['type' => E_ERROR, 'message' => 'fatal', 'file' => __FILE__, 'line' => __LINE__]);
        ActionScheduler::store()->mark_failure((string) $action);
        do_action('action_scheduler_failed_execution', $action, new Exception('late'), 'integration');
        self::assertSame(0, (new WpRedelivery(self::GROUP, new NullLogger()))->reconcile());

        self::assertSame([$copy], self::actions(), 'one copy, whatever brings the original back to failed');
        self::assertSame([$action], self::actions('canceled'));
        self::assertContains(sprintf('Failed again after it was handled (Redelivered as action %d (redelivery 1)); not redelivered again.', $copy), $this->logsOf($action));
    }

    #[Test]
    public function aLateFailureBetweenTheClaimAndTheRetireMakesNoSecondCopy(): void
    {
        $this->bootPlugin();
        $action = $this->failedAction();
        $late = static function () use ($action): void {
            // The copy is stored and the original is still claimed.
            ActionScheduler::store()->mark_failure((string) $action);
        };
        add_action('action_scheduler_stored_action', $late);
        do_action('action_scheduler_failed_execution', $action, new Exception('x'), 'integration');
        remove_action('action_scheduler_stored_action', $late);
        [$copy] = self::actions();
        self::assertSame([$action], self::actions('failed'), 'the late UPDATE won over the retire');

        do_action('action_scheduler_failed_action', $action, 300);
        self::assertSame(0, (new WpRedelivery(self::GROUP, new NullLogger()))->reconcile());

        self::assertSame([$copy], self::actions());
        self::assertSame([$action], self::actions('canceled'));
    }

    #[Test]
    public function aCopyWhoseRunnerDiedBeforeTheRetireIsFoundBySupersedes(): void
    {
        $this->bootPlugin();
        $action = $this->failedAction();
        // The runner stored the copy and died before its log line and retire.
        $copy = as_schedule_single_action(time() + 60, WpMessengerHooks::hookFor(self::GROUP), [WpRedelivery::copy(self::argumentOf($action), 1, $action)], self::GROUP);

        do_action('action_scheduler_failed_execution', $action, new Exception('x'), 'integration');

        self::assertSame([$copy], self::actions(), 'the copy that names the original is the only one');
        self::assertSame([$action], self::actions('canceled'));
    }

    #[Test]
    public function aShortCopyStoredWholeInArgsIsFoundBySupersedes(): void
    {
        $this->bootPlugin();
        $hook = WpMessengerHooks::hookFor(self::GROUP);
        // A malformed argument short enough for the args column: no message,
        // so a redelivery retires it; the copy search must read that column too.
        $original = as_schedule_single_action(time(), $hook, [['id' => 'short']], self::GROUP);
        ActionScheduler::store()->mark_failure((string) $original);
        $copy = as_schedule_single_action(time() + 60, $hook, [[WpRedelivery::SUPERSEDES => $original]], self::GROUP);
        self::assertNull($GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SELECT extended_args FROM ' . $GLOBALS['wpdb']->prefix . 'actionscheduler_actions WHERE action_id = %d', $copy)), 'stored whole in args');

        do_action('action_scheduler_failed_execution', $original, new Exception('x'), 'integration');

        self::assertSame([$copy], self::actions());
        self::assertContains(sprintf('Failed again after it was handled (Redelivered as action %d); not redelivered again.', $copy), $this->logsOf($original));
    }

    #[Test]
    public function anOriginalSentToTheFailureTableThatFailsAgainKeepsOneRow(): void
    {
        $this->bootPlugin();
        $action = $this->failedAction();
        $argument = self::argumentOf($action);
        $serializer = new CommandSerializer();
        // Its type has one retry, and it had it.
        $spent = $serializer->encode($serializer->decode($argument)->with(new RedeliveryStamp(1)));
        $GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare('UPDATE ' . $GLOBALS['wpdb']->prefix . 'actionscheduler_actions SET extended_args = %s WHERE action_id = %d', wp_json_encode([['headers' => $spent['headers'] ?? []] + $argument]), $action));

        do_action('action_scheduler_failed_execution', $action, new Exception('x'), 'integration');
        ActionScheduler::store()->mark_failure((string) $action);
        do_action('action_scheduler_unexpected_shutdown', $action, ['type' => E_ERROR, 'message' => 'fatal', 'file' => __FILE__, 'line' => __LINE__]);

        self::assertSame([], self::actions());
        self::assertSame([$action], self::actions('canceled'));
        $kept = [...(new WpFailureTransport($GLOBALS['wpdb'], QueueFixtureKernel::FAILURE_TABLE, new CommandSerializer(), new RecordingLogger()))->all()];
        self::assertCount(1, $kept, 'one row in the failure table');
    }

    #[Test]
    public function twoRunnersRedeliverOneFailedActionOnce(): void
    {
        $this->bootPlugin();
        $action = $this->failedAction();
        $second = new WpRedelivery(self::GROUP, new NullLogger());
        $interleaved = false;
        // A second runner sees the same failed id while the first one stores its copy.
        $race = static function () use ($action, $second, &$interleaved): void {
            if (!$interleaved) {
                $interleaved = true;
                $second->onFailedExecution($action);
            }
        };
        add_action('action_scheduler_stored_action', $race);

        do_action('action_scheduler_failed_execution', $action, new Exception('x'), 'integration');
        remove_action('action_scheduler_stored_action', $race);

        self::assertTrue($interleaved);
        self::assertCount(1, self::actions(), 'the runner that lost the claim schedules no copy');
        self::assertSame([], self::actions('failed'));
    }

    #[Test]
    public function aClaimLeftByADeadRunnerIsRedeliveredByTheNextReconcile(): void
    {
        $this->bootPlugin();
        $action = $this->failedAction();
        // The runner died after its claim and before the copy.
        self::assertTrue(ActionSchedulerSupport::claimFailed($action));
        self::assertSame(ActionSchedulerSupport::STATUS_REDELIVERING, $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SELECT status FROM ' . $GLOBALS['wpdb']->prefix . 'actionscheduler_actions WHERE action_id = %d', $action)), 'the status fits the column');
        self::assertSame(0, (new WpRedelivery(self::GROUP, new NullLogger()))->reconcile(), 'a fresh claim belongs to its runner');

        $GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare('UPDATE ' . $GLOBALS['wpdb']->prefix . 'actionscheduler_actions SET last_attempt_gmt = %s WHERE action_id = %d', '2000-01-01 00:00:00', $action));

        self::assertSame(1, (new WpRedelivery(self::GROUP, new NullLogger()))->reconcile());
        self::assertCount(1, self::actions());
        self::assertSame(1, self::argumentOf(self::actions()[0])['redelivery']);
    }

    #[Test]
    public function ignoresOtherHooks(): void
    {
        $this->bootPlugin();
        $other = as_enqueue_async_action('globex_messenger_envelope', [['id' => 'x', 'redelivery' => 0]], 'globex');
        $sameHookOtherGroup = as_enqueue_async_action(WpMessengerHooks::hookFor(self::GROUP), [['id' => 'y', 'redelivery' => 0]], 'globex');
        ActionScheduler::store()->mark_failure((string) $other);
        ActionScheduler::store()->mark_failure((string) $sameHookOtherGroup);

        do_action('action_scheduler_failed_action', $other, 300);
        do_action('action_scheduler_failed_action', $sameHookOtherGroup, 300);

        // Both actions are created in the same second: their order by date is not fixed.
        $failed = self::actions('failed', 'globex');
        sort($failed);
        $expected = [$other, $sameHookOtherGroup];
        sort($expected);
        self::assertSame($expected, $failed, "another plugin's actions stay as they are");
        self::assertSame([], self::actions('pending', 'globex'));
        self::resetQueue('globex');
    }

    #[Test]
    public function delayDoublesAndCaps(): void
    {
        self::assertSame([60, 120, 240, 480], array_map(WpRedelivery::delay(...), [0, 1, 2, 3]));
        self::assertSame(61_440, WpRedelivery::delay(10));
        self::assertSame(86_400, WpRedelivery::delay(11));
        self::assertSame(86_400, WpRedelivery::delay(1_000));
        self::assertSame(300, WpRedelivery::leaseDelay(0), 'a lease never comes before the failure period');
        self::assertSame(480, WpRedelivery::leaseDelay(3));
    }

    #[Test]
    public function reconcileRedeliversAfterAFailedBoot(): void
    {
        // The action failed in a request where the plugin did not boot: no hook saw it.
        $id = $this->sendWithoutThePlugin();
        self::runAction($id);
        self::assertSame([$id], self::actions('failed'));

        $this->bootPlugin();
        do_action('action_scheduler_before_process_queue');

        self::assertSame([], self::actions('failed'));
        self::assertSame(1, self::argumentOf(self::actions()[0])['redelivery']);
    }

    #[Test]
    public function reconcileRedeliversAfterReactivation(): void
    {
        $this->bootPlugin();
        QueueFixtureKernel::deactivate();
        $this->forgetThePlugin();
        $id = $this->sendWithoutThePlugin();
        self::runAction($id);
        self::assertSame([$id], self::actions('failed'), 'with no callback, Action Scheduler marks the action failed');

        $this->bootPlugin();
        do_action('action_scheduler_before_process_queue');
        self::runAction(self::actions()[0]);

        self::assertSame(['inactive'], ConformanceCommandHandler::$handled, 'no message lost across the deactivation');
    }

    #[Test]
    public function aZeroScheduleIsLoggedAndRetried(): void
    {
        $logger = new RecordingLogger();
        $redelivery = new WpRedelivery(self::GROUP, $logger);
        $action = $this->failedAction(false);
        $refuse = static fn (): int => 0;

        add_filter('pre_as_schedule_single_action', $refuse);
        $redelivery->onFailedAction($action);
        remove_filter('pre_as_schedule_single_action', $refuse);

        self::assertCount(1, $logger->lines('critical'));
        self::assertSame([$action], self::actions('failed'), 'the failed action is left for the next reconcile');

        self::assertSame(1, $redelivery->reconcile());
        self::assertSame([], self::actions('failed'));
    }

    #[Test]
    public function keepsTheHandledStamp(): void
    {
        $envelope = new Envelope(new ConformanceCommand('half'), [new HandledStamp(null, 'first_handler')]);
        $encoded = (new CommandSerializer())->encode($envelope);
        $id = as_enqueue_async_action(WpMessengerHooks::hookFor(self::GROUP), [['id' => 'h', 'origin' => 'action-scheduler', 'body' => $encoded['body'], 'headers' => $encoded['headers'], 'transport' => 'async', 'redelivery' => 2]], self::GROUP);
        ActionScheduler::store()->mark_failure((string) $id);

        (new WpRedelivery(self::GROUP, new NullLogger()))->onFailedExecution($id);

        $copy = self::argumentOf(self::actions()[0]);
        self::assertSame(3, $copy['redelivery']);
        self::assertEqualsWithDelta(time() + 240, ActionScheduler::store()->get_date((string) self::actions()[0])->getTimestamp(), 2);
        self::assertSame('first_handler', (new CommandSerializer())->decode($copy)->last(HandledStamp::class)?->getHandlerName(), 'a retry never repeats a handler that already succeeded');
    }

    #[Test]
    public function aFailedBootKeepsTheWpCronMessage(): void
    {
        $hook = WpMessengerHooks::hookFor(self::GROUP);
        $argument = ['id' => 'boot1', 'origin' => WpActionSchedulerTransport::ORIGIN_WP_CRON, 'transport' => 'async', 'redelivery' => 0];

        // wp-cron.php removed the event; the plugin did not boot; no lease is pending.
        WpCronLease::rescheduleAfterFailedBoot(self::GROUP, $argument);

        $events = self::cronEvents($hook);
        self::assertCount(1, $events);
        self::assertSame('boot1', $events[0]['args'][0]['id']);
        self::assertSame(1, $events[0]['args'][0]['redelivery']);
    }

    #[Test]
    public function aDeactivatedPluginKeepsItsPendingWpCronMessages(): void
    {
        $this->bootPlugin();
        $hook = WpMessengerHooks::hookFor(self::GROUP);
        $this->fallback()->send(new Envelope(new ConformanceCommand('parked')));
        $before = self::cronEvents($hook);
        self::assertCount(2, $before);

        QueueFixtureKernel::deactivate();
        self::assertSame([], self::cronEvents($hook), 'WP-Cron never consumes them without a callback');

        QueueFixtureKernel::activate();
        self::assertEqualsCanonicalizing($before, self::cronEvents($hook), 'the activation schedules them again');
        self::assertFalse(get_option(self::GROUP . WpRedelivery::PARKED_OPTION_SUFFIX));
    }

    #[Test]
    public function aFatalBeforeTheLeaseKeepsTheMessage(): void
    {
        $hook = WpMessengerHooks::hookFor(self::GROUP);
        $this->fallback()->send(new Envelope(new ConformanceCommand('lost?')));
        $original = array_values(array_filter(self::cronEvents($hook), static fn (array $event): bool => !isset($event['args'][0]['lease'])))[0];

        // wp-cron.php removed the event, and the process died before WpCronLease ran.
        wp_unschedule_event($original['timestamp'], $hook, $original['args']);

        self::assertTrue(WpCronLease::hasPendingLease($hook, $original['args'][0]['id']), 'the lease of send() is still pending: it is the next attempt');
    }

    /**
     * @return list<string>
     */
    private function logsOf(int $action): array
    {
        return array_map(static fn (ActionScheduler_LogEntry $entry): string => $entry->get_message(), ActionScheduler::logger()->get_logs((string) $action));
    }

    /**
     * An action of the plugin's hook, failed, with a well-formed argument.
     */
    private function failedAction(bool $throughTheBus = true): int
    {
        if ($throughTheBus) {
            $this->bus()->dispatch(new ConformanceCommand('failed'));
            [$id] = self::actions();
        } else {
            $id = $this->sendWithoutThePlugin();
        }

        ActionSchedulerSupport::log($id, WpRedelivery::NOTE_STARTED);
        ActionScheduler::store()->mark_failure((string) $id);

        return $id;
    }

    /** An action that Action Scheduler failed with no callback of the plugin. */
    private function neverBegun(object $command): int
    {
        $this->bus()->dispatch($command);
        [$id] = self::actions();
        ActionScheduler::store()->mark_failure((string) $id);

        return $id;
    }

    private function withRetries(int $action, int $retries): int
    {
        $argument = self::argumentOf($action);
        $serializer = new CommandSerializer();
        $spent = $serializer->encode($serializer->decode($argument)->with(new RedeliveryStamp($retries)));
        $this->rewrite($action, ['headers' => $spent['headers'] ?? []] + $argument);

        return $action;
    }

    /** @param array<string, mixed> $argument */
    private function rewrite(int $action, array $argument): void
    {
        $GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare('UPDATE ' . $GLOBALS['wpdb']->prefix . 'actionscheduler_actions SET extended_args = %s WHERE action_id = %d', wp_json_encode([$argument]), $action));
    }

    private function sendWithoutThePlugin(): int
    {
        $this->fallbackTransport(true)->send(new Envelope(new ConformanceCommand('inactive')));

        return self::actions()[0];
    }

    private function fallback(): WpActionSchedulerTransport
    {
        return $this->fallbackTransport(false);
    }

    private function fallbackTransport(bool $actionScheduler): WpActionSchedulerTransport
    {
        return new WpActionSchedulerTransport('async', WpMessengerHooks::hookFor(self::GROUP), self::GROUP, new CommandSerializer(), $actionScheduler);
    }

    /**
     * Runs a callback in the middle of the work of each message, with the
     * worker that runs it. Its answers come in the list, in order.
     *
     * @param Closure(Worker): array<int, mixed> $callback
     *
     * @return ArrayObject<int, array<int, mixed>>
     */
    private function whileItRuns(Closure $callback): ArrayObject
    {
        $dispatcher = QueueFixtureKernel::get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $worker = null;

        /** @var ArrayObject<int, array<int, mixed>> $answers */
        $answers = new ArrayObject();
        $dispatcher->addListener(WorkerStartedEvent::class, static function (WorkerStartedEvent $event) use (&$worker): void {
            $worker = $event->getWorker();
        });
        $dispatcher->addListener(WorkerMessageReceivedEvent::class, static function () use (&$worker, $callback, $answers): void {
            self::assertInstanceOf(Worker::class, $worker);
            $answers[] = $callback($worker);
        });

        return $answers;
    }

    private function dateLastAttempt(int $action, int $at): void
    {
        global $wpdb;

        $wpdb->update($wpdb->prefix . 'actionscheduler_actions', ['last_attempt_gmt' => gmdate('Y-m-d H:i:s', $at)], ['action_id' => $action]);
    }

    private function lastAttempt(int $action): int
    {
        global $wpdb;

        return (int) strtotime($wpdb->get_var($wpdb->prepare("SELECT last_attempt_gmt FROM {$wpdb->prefix}actionscheduler_actions WHERE action_id = %d", $action)) . ' UTC');
    }

    /**
     * @return list<Envelope>
     */
    private function failures(): array
    {
        return array_values([...(new WpFailureTransport($GLOBALS['wpdb'], QueueFixtureKernel::FAILURE_TABLE, new CommandSerializer(), new RecordingLogger()))->all()]);
    }
}
