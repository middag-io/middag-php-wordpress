<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Bus;

use Closure;
use Middag\WordPress\Exception\WpTransportException;
use Middag\WordPress\Support\ActionSchedulerSupport;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The host's redelivery of a delivery that never completed (WP-010, rule 12):
 * a plumbing failure, a fatal error, a run past the failure period or a
 * failed boot. A handler failure never reaches it: the task never rethrows
 * one, and Symfony's retry strategy owns handler retries.
 *
 * On Action Scheduler, each of the three failure hooks and `reconcile()`
 * first claim the failed action with one conditional UPDATE of its status,
 * so of the runners that see the same failed id only one goes on. That one
 * schedules one copy of the argument with `redelivery + 1`, after
 * `min(60 * 2 ** redelivery, 86400)` seconds, then retires the failed action:
 * it becomes `canceled` with a log line naming the copy, so the logs that say
 * why it failed stay on Action Scheduler's screen until its cleaner's
 * retention, and it is redelivered once. Action Scheduler can mark the retired
 * action failed again (its `mark_failure()` ignores the status), so before it
 * copies, a runner looks for the log line of an earlier copy or failure-table
 * entry and for a copy that names the action in `supersedes`: an action found
 * there is retired again and never copied twice. A claim whose runner died
 * before the retire is taken over by a reconcile after the failure period,
 * which finds the copy the same way.
 *
 * **A timed-out action may still run.** Action Scheduler marks an action
 * failed when it runs past its failure period, whatever the process is still
 * doing. The original is retired, never deleted, so a run that goes on
 * completes normally; the copy carries `supersedes`, the id of the action it
 * replaces, and {@see WpMessengerTask} skips a copy whose original completed
 * before the copy started. Nothing locks the original between that check and
 * the handler, so delivery stays at least once.
 *
 * **A copy that no longer fits.** A copy is the argument plus `redelivery` and
 * `supersedes`. The transport keeps room for them under the 8000 characters
 * Action Scheduler stores; a copy that still does not fit (an argument written
 * before that room was kept) goes to the failure table, never back to a claim
 * the next reconcile would fail on again. Without a failure table there is
 * nowhere to send it: the claim goes back and each reconcile logs it. On WP-Cron the lease of {@see WpCronLease} is
 * the redelivery; {@see park()} and {@see unpark()} keep the pending events of
 * an inactive plugin out of WP-Cron's reach.
 *
 * **Cap.** A delivery redelivered `$maxRedeliveries` times (rule 13; a
 * message that kills the process every time) is not copied again: it goes to
 * the plugin's failure table with an `ErrorDetailsStamp`, through
 * {@see WpFailureRoute}, and the failed action is retired. When the table
 * refuses it, the claim is released and the next reconcile tries again.
 *
 * **A lost delivery is a failed attempt of its type.** The retry strategy of the
 * transport says how many there are and how long each waits
 * ({@see WpFailureRoute::nextAttempt()}); after the last one the message goes to
 * the failure table the same way. The cap above holds only for what no strategy
 * counts: a delivery that does not decode, and an action that failed before it
 * reached the plugin, because it was inactive or did not boot. The task hook
 * writes {@see self::NOTE_STARTED} in the log of the action before the work, and
 * an action without that line is not an attempt.
 *
 * **A type that holds.** The first lost delivery of a message whose type
 * declares `#[Delivery(onLost: OnLost::Hold)]` goes to the failure table the
 * same way, and waits there for a person: nobody knows whether the work ran.
 * So does one without the line of the start, because an action that a version
 * before that line ran and lost looks the same; the reason in the table says that
 * nothing tells whether the work began.
 *
 * Only Action Scheduler's database store is supported: the claim and the
 * stale-claim scan are SQL over its `actionscheduler_actions` table.
 *
 * @internal
 */
final readonly class WpRedelivery
{
    /** Action Scheduler's default `action_scheduler_failure_period`. */
    public const int FAILURE_PERIOD = 300;

    public const int MAX_DELAY = 86400;

    public const int DEFAULT_MAX_REDELIVERIES = 5;

    public const string PARKED_OPTION_SUFFIX = '_messenger_parked';

    /** The argument key of a copy that names the action it replaces. */
    public const string SUPERSEDES = 'supersedes';

    /** The start of the log line of an action that was copied. */
    public const string NOTE_REDELIVERED = 'Redelivered as action';

    /** The start of the log line of an action that went to the failure table. */
    public const string NOTE_FAILURE_TABLE = 'Sent to the failure table';

    /** The log line of an action that reached the plugin: only that one is an attempt when it is lost. */
    public const string NOTE_STARTED = 'The plugin took the message.';

    /** The characters a copy adds to the argument the transport wrote: `redelivery`, `supersedes` and the one stamp with the count of the attempts. */
    public const int COPY_RESERVE = 320;

    /**
     * @param null|Closure(): WpFailureRoute $failures        the way to the failure table; null keeps redelivering past the cap
     * @param int                            $maxRedeliveries the redeliveries before a delivery goes to the failure table
     */
    public function __construct(private string $component, private LoggerInterface $logger, private ?Closure $failures = null, private int $maxRedeliveries = self::DEFAULT_MAX_REDELIVERIES) {}

    /**
     * Whether a delivery that was redelivered `$redelivery` times goes to the
     * failure table instead of being copied again.
     */
    public static function capped(int $redelivery, int $maxRedeliveries): bool
    {
        return $redelivery >= $maxRedeliveries;
    }

    /**
     * The argument of the copy that redelivers `$actionId`: the argument the
     * transport wrote, with the redelivery number and the id it supersedes.
     *
     * @param array<array-key, mixed> $argument
     *
     * @return array<array-key, mixed>
     *
     * @internal
     */
    public static function copy(array $argument, int $redelivery, int $actionId): array
    {
        $copy = ['origin' => WpActionSchedulerTransport::ORIGIN_ACTION_SCHEDULER, 'redelivery' => $redelivery, self::SUPERSEDES => $actionId] + $argument;
        unset($copy['lease']);

        return $copy;
    }

    /**
     * The delay before redelivery number `$redelivery + 1`.
     */
    public static function delay(int $redelivery): int
    {
        return min(60 * 2 ** max(0, min($redelivery, 16)), self::MAX_DELAY);
    }

    /**
     * The delay of a WP-Cron lease: the redelivery delay, never less than the
     * failure period.
     */
    public static function leaseDelay(int $redelivery): int
    {
        return max(self::FAILURE_PERIOD, self::delay($redelivery));
    }

    /** `action_scheduler_failed_execution`. */
    public function onFailedExecution(int|string $actionId): void
    {
        $this->redeliver((int) $actionId);
    }

    /** `action_scheduler_unexpected_shutdown`. */
    public function onUnexpectedShutdown(int|string $actionId): void
    {
        $this->redeliver((int) $actionId);
    }

    /** `action_scheduler_failed_action`. */
    public function onFailedAction(int|string $actionId): void
    {
        $this->redeliver((int) $actionId);
    }

    /**
     * Redelivers at most `$limit` failed actions of the component's hook and
     * group: what failed while the plugin was inactive or did not boot, and
     * what a hook could not see.
     *
     * @return int the number of actions redelivered
     */
    public function reconcile(int $limit = 50): int
    {
        $redelivered = 0;

        $hook = WpMessengerHooks::hookFor($this->component);

        foreach (ActionSchedulerSupport::actionIds($hook, $this->component, 'failed', $limit) as $actionId) {
            $redelivered += $this->redeliver($actionId) ? 1 : 0;
        }

        $staleBefore = time() - self::FAILURE_PERIOD;

        foreach (ActionSchedulerSupport::staleClaimIds($hook, $this->component, $staleBefore, max(0, $limit - $redelivered)) as $actionId) {
            $redelivered += $this->redeliver($actionId, $staleBefore) ? 1 : 0;
        }

        return $redelivered;
    }

    /**
     * Moves the pending WP-Cron events of the component's messenger hook,
     * leases included, into the parked option and unschedules them. Needs no
     * container: the deactivation calls it.
     *
     * @return int the number of events parked
     */
    public static function park(string $component): int
    {
        $hook = WpMessengerHooks::hookFor($component);
        $parked = self::parked($component);
        $count = 0;

        foreach (_get_cron_array() as $timestamp => $hooks) {
            foreach ($hooks[$hook] ?? [] as $event) {
                $args = \is_array($event['args'] ?? null) ? array_values($event['args']) : [];
                $parked[] = ['timestamp' => (int) $timestamp, 'args' => $args];
                wp_unschedule_event((int) $timestamp, $hook, $args);
                ++$count;
            }
        }

        if ($parked !== []) {
            update_option($component . self::PARKED_OPTION_SUFFIX, $parked, false);
        }

        return $count;
    }

    /**
     * Schedules the parked events again and deletes the option. Needs no
     * container: the activation calls it.
     *
     * @return int the number of events scheduled again
     */
    public static function unpark(string $component): int
    {
        $hook = WpMessengerHooks::hookFor($component);
        $count = 0;

        foreach (self::parked($component) as $event) {
            if (!is_wp_error(wp_schedule_single_event($event['timestamp'], $hook, $event['args'], true))) {
                ++$count;
            }
        }

        delete_option($component . self::PARKED_OPTION_SUFFIX);

        return $count;
    }

    /**
     * @return list<array{timestamp: int, args: list<mixed>}>
     */
    private static function parked(string $component): array
    {
        $parked = get_option($component . self::PARKED_OPTION_SUFFIX, []);
        $events = [];

        foreach (\is_array($parked) ? $parked : [] as $event) {
            if (\is_array($event) && \is_int($event['timestamp'] ?? null) && \is_array($event['args'] ?? null)) {
                $events[] = ['timestamp' => $event['timestamp'], 'args' => array_values($event['args'])];
            }
        }

        return $events;
    }

    private function redeliver(int $actionId, ?int $staleBefore = null): bool
    {
        $hook = WpMessengerHooks::hookFor($this->component);
        $action = ActionSchedulerSupport::action($actionId);

        if ($action === null || $action['hook'] !== $hook || $action['group'] !== $this->component) {
            return false;
        }

        if (!ActionSchedulerSupport::claimFailed($actionId, $staleBefore)) {
            // Another runner claimed it, or it is no longer failed.
            return false;
        }

        // Action Scheduler marks an action failed with an UPDATE that ignores
        // its status (a fatal error or a rethrow reported late), so a retired
        // original can come back as failed. One that was already copied or
        // sent to the failure table is retired again, never copied twice.
        $handled = $this->handledBefore($hook, $actionId);

        if ($handled !== null) {
            ActionSchedulerSupport::retire($actionId, sprintf('Failed again after it was handled (%s); not redelivered again.', $handled));

            return false;
        }

        $argument = array_values($action['args'])[0] ?? null;

        if (!\is_array($argument) || !\is_string($argument['id'] ?? null)) {
            $this->logger->error('A failed messenger action of {component} carries no message argument; it is retired.', ['component' => $this->component, 'action_id' => $actionId]);
            ActionSchedulerSupport::retire($actionId, 'Retired: the action carries no message argument to redeliver.');

            return false;
        }

        $redelivery = \is_int($argument['redelivery'] ?? null) ? $argument['redelivery'] : 0;

        $transport = \is_string($argument['transport'] ?? null) ? $argument['transport'] : '?';
        $seconds = self::delay($redelivery);

        if ($this->failures instanceof Closure) {
            $started = ActionSchedulerSupport::logStartingWith($actionId, [self::NOTE_STARTED]) !== null;

            if (($this->failures)()->holdsWhenLost($transport, $argument, $started)) {
                return $this->giveUp($actionId, $argument, $started ? WpFailureRoute::HELD : WpFailureRoute::HELD_NOT_SEEN);
            }

            $next = $started ? ($this->failures)()->nextAttempt($transport, $argument) : null;

            if ($next === false) {
                return $this->giveUp($actionId, $argument, WpFailureRoute::LAST_LOST);
            }

            if ($next !== null) {
                ['argument' => $argument, 'seconds' => $seconds] = $next;
            } elseif (self::capped($redelivery, $this->maxRedeliveries)) {
                return $this->giveUp($actionId, $argument, sprintf('the delivery never completed after %d redeliveries', $redelivery));
            }
        }

        $copy = self::copy($argument, $redelivery + 1, $actionId);

        if ($this->failures instanceof Closure && \strlen((string) wp_json_encode([$copy])) > WpActionSchedulerTransport::MAX_ARGUMENT_LENGTH) {
            return $this->giveUp($actionId, $argument, sprintf('the redelivery copy is above the %d characters Action Scheduler stores', WpActionSchedulerTransport::MAX_ARGUMENT_LENGTH));
        }

        try {
            $copyId = ActionSchedulerSupport::scheduleSingle(time() + $seconds, $hook, [$copy], $this->component);
        } catch (WpTransportException $wpTransportException) {
            $this->logger->critical('The redelivery of a failed messenger action of {component} was not scheduled; the next reconcile tries again.', [
                'component' => $this->component,
                'action_id' => $actionId,
                'exception' => $wpTransportException,
            ]);
            ActionSchedulerSupport::releaseFailed($actionId);

            return false;
        }

        ActionSchedulerSupport::retire($actionId, sprintf('%s %d (redelivery %d).', self::NOTE_REDELIVERED, $copyId, $redelivery + 1));

        return true;
    }

    /**
     * @param array<array-key, mixed> $argument
     */
    private function giveUp(int $actionId, array $argument, string $reason): bool
    {
        \assert($this->failures instanceof Closure);
        $transport = \is_string($argument['transport'] ?? null) ? $argument['transport'] : '?';

        try {
            ($this->failures)()->giveUp($transport, $argument, $reason);
        } catch (Throwable $throwable) {
            $this->logger->critical('A failed messenger action of {component} could not reach the failure table ({reason}); the next reconcile tries again.', [
                'component' => $this->component,
                'reason' => $reason,
                'action_id' => $actionId,
                'exception' => $throwable,
            ]);
            ActionSchedulerSupport::releaseFailed($actionId);

            return false;
        }

        ActionSchedulerSupport::retire($actionId, sprintf('%s: %s.', self::NOTE_FAILURE_TABLE, $reason));

        return true;
    }

    /**
     * How the action was handled before it failed again: its own log line, or
     * a copy that names it when the runner died before the log line.
     */
    private function handledBefore(string $hook, int $actionId): ?string
    {
        $note = ActionSchedulerSupport::logStartingWith($actionId, [self::NOTE_REDELIVERED, self::NOTE_FAILURE_TABLE]);

        if ($note !== null) {
            return rtrim($note, '.');
        }

        $copyId = ActionSchedulerSupport::copyOf($hook, $this->component, self::SUPERSEDES, $actionId);

        return $copyId === null ? null : sprintf('%s %d', self::NOTE_REDELIVERED, $copyId);
    }
}
