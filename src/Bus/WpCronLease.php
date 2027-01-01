<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Bus;

use Closure;
use Middag\WordPress\Database\WpNamedLock;
use Middag\WordPress\Support\CronSupport;
use Middag\WordPress\Support\GlobalsSupport;
use Psr\Log\LoggerInterface;
use Throwable;
use wpdb;

/**
 * The lease of a message sent on the WP-Cron fallback (WP-010, rules 6 and 12).
 *
 * `wp-cron.php` removes an event before it runs the hook, so a run that dies
 * would lose its message. Each attempt therefore leaves a lease: the same
 * argument with `redelivery + 1` and a `lease` token, scheduled after the wait
 * that the retry strategy of its transport says, and never less than five
 * minutes, because the run may still be going. The lease is renewed before the task is
 * built, removed when the task returns, and left when the task rethrows or
 * the process dies, so it runs as the next attempt. An id runs at most once
 * per process: a lease that was due in the same cron run as its original is
 * skipped. It also runs in one process at a time: a second one that reads the
 * same event, or a lease that comes while the work still goes, leaves it alone.
 * The lock is of the database connection, so a process that dies frees it.
 *
 * A task that throws never leaves this callback: `wp-cron.php` does not catch,
 * and an exception would stop every due event of the site until the next
 * run. It is logged at `critical` and the lease stays, so the message runs
 * again. A lease past the redelivery cap (rule 13) goes to the failure table
 * through {@see WpFailureRoute} instead of running, and so does the first
 * lease of a message whose type holds a lost delivery.
 *
 * @internal
 */
final class WpCronLease
{
    /** How the token of a lease begins when no run wrote it. No other token has this letter. */
    private const string NOT_STARTED = 'w';

    /** @var array<string, true> the ids this process already ran */
    private array $ran = [];

    /**
     * @param Closure(): WpMessengerTask     $task     the service closure of the task
     * @param null|Closure(): WpFailureRoute $failures the way to the failure table; null keeps redelivering past the cap
     */
    public function __construct(private readonly string $component, private readonly Closure $task, private readonly LoggerInterface $logger, private readonly ?Closure $failures = null, private readonly int $maxRedeliveries = WpRedelivery::DEFAULT_MAX_REDELIVERIES) {}

    /**
     * @param array<string, mixed> $argument
     */
    public function __invoke(array $argument): void
    {
        $id = $argument['id'] ?? null;

        if (!\is_string($id)) {
            $this->run($argument);

            return;
        }

        if (isset($this->ran[$id])) {
            return;
        }

        $this->ran[$id] = true;
        $wpdb = GlobalsSupport::wpdb();
        $lock = $wpdb instanceof wpdb ? new WpNamedLock($wpdb, $this->component . '_message_' . $id) : null;

        if ($lock?->take() === false) {
            $this->leaveToTheOther($id, $argument);

            return;
        }

        try {
            $this->attempt($id, $argument);
        } finally {
            $lock?->release();
        }
    }

    /**
     * The lease of an attempt: the next attempt of the same message.
     *
     * @param array<string, mixed> $argument
     * @param bool                 $started  false for the lease that is written with the message, before any run
     *
     * @return array<string, mixed>
     */
    public static function leaseOf(array $argument, bool $started = true): array
    {
        $redelivery = \is_int($argument['redelivery'] ?? null) ? $argument['redelivery'] : 0;

        // A token, not a flag: WP-Cron drops an event equal to one scheduled
        // within ten minutes, so each lease must differ from the previous one.
        return ['redelivery' => $redelivery + 1, 'lease' => $started ? bin2hex(random_bytes(4)) : self::NOT_STARTED . substr(bin2hex(random_bytes(4)), 1)] + $argument;
    }

    /**
     * Whether a lease of the message is pending in the cron array.
     */
    public static function hasPendingLease(string $hook, string $id): bool
    {
        foreach (_get_cron_array() as $hooks) {
            foreach ($hooks[$hook] ?? [] as $event) {
                $argument = $event['args'][0] ?? null;

                if (\is_array($argument) && ($argument['id'] ?? null) === $id && isset($argument['lease'])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The WP-Cron side of a failed boot (WP-011, "Failure"): WP-Cron removed
     * the event before it ran, so the argument is scheduled again with
     * `redelivery + 1`, unless a lease of the same message is still pending.
     * Needs no container.
     *
     * @param array<string, mixed> $argument
     */
    public static function rescheduleAfterFailedBoot(string $component, array $argument): void
    {
        $hook = WpMessengerHooks::hookFor($component);
        $id = $argument['id'] ?? null;

        if (!\is_string($id) || self::hasPendingLease($hook, $id)) {
            return;
        }

        $redelivery = \is_int($argument['redelivery'] ?? null) ? $argument['redelivery'] : 0;
        $copy = ['redelivery' => $redelivery + 1] + $argument;

        wp_schedule_single_event(time() + WpRedelivery::leaseDelay($redelivery), $hook, [$copy], true);
    }

    /**
     * Another process runs this message now: two visits read the same event, or the
     * work outlives its lease. WP-Cron took the event away, so a lease comes back,
     * for the case that the other one dies.
     *
     * @param array<string, mixed> $argument
     */
    private function leaveToTheOther(string $id, array $argument): void
    {
        $hook = WpMessengerHooks::hookFor($this->component);
        CronSupport::forgetWhatWasRead();

        // The message itself has one already, written with it or by the other process.
        if (isset($argument['lease']) && !self::hasPendingLease($hook, $id)) {
            $redelivery = \is_int($argument['redelivery'] ?? null) ? $argument['redelivery'] : 1;
            wp_schedule_single_event(time() + WpRedelivery::FAILURE_PERIOD, $hook, [self::leaseOf(['redelivery' => $redelivery - 1] + $argument, self::isOfARun($argument))], true);
        }
    }

    /**
     * @param array<string, mixed> $argument
     */
    private function attempt(string $id, array $argument): void
    {
        $hook = WpMessengerHooks::hookFor($this->component);
        $redelivery = \is_int($argument['redelivery'] ?? null) ? $argument['redelivery'] : 0;

        // A WP-Cron argument carries the number of the attempt it is: the
        // original is 0, its lease 1. It runs while it is at most the last
        // redelivery, so both hosts run `$maxRedeliveries` redeliveries.
        // It holds for what no retry strategy counts: a delivery that does not
        // decode, and one that waited for a plugin that did not boot.
        $capped = WpRedelivery::capped($redelivery - 1, $this->maxRedeliveries);

        // A lease that runs says that the attempt before it was lost, which is a
        // failed attempt of its type, when it began. Its wait has passed already.
        $transport = \is_string($argument['transport'] ?? null) ? $argument['transport'] : '?';

        if ($this->failures instanceof Closure && isset($argument['lease'])) {
            $started = self::isOfARun($argument);

            if (($this->failures)()->holdsWhenLost($transport, $argument, $started)) {
                $this->giveUp($hook, $id, $argument, $redelivery, $started ? WpFailureRoute::HELD : WpFailureRoute::HELD_NOT_SEEN);

                return;
            }

            $next = $started ? ($this->failures)()->nextAttempt($transport, $argument) : null;

            if ($next === false) {
                $this->giveUp($hook, $id, $argument, $redelivery, WpFailureRoute::LAST_LOST);

                return;
            }

            if ($next !== null) {
                $argument = $next['argument'];
                $capped = false;
            }
        }

        if ($this->failures instanceof Closure && $capped) {
            $this->giveUp($hook, $id, $argument, $redelivery, sprintf('the delivery never completed after %d redeliveries', $redelivery - 1));

            return;
        }

        $lease = self::leaseOf($argument);
        $at = time() + $this->wait($transport, $argument, $redelivery);
        $scheduled = wp_schedule_single_event($at, $hook, [$lease], true);

        if (is_wp_error($scheduled)) {
            $this->logger->critical('The WP-Cron lease of a message of transport {transport} could not be scheduled; the message did not run.', [
                'transport' => \is_string($argument['transport'] ?? null) ? $argument['transport'] : '?',
                'id' => $id,
            ]);

            return;
        }

        $this->unscheduleLeases($hook, $id, $lease);

        // The work may ask for more time: the lease moves to a later moment,
        // the new one written before the old one goes.
        $moreTime = function (int $seconds) use (&$at, &$lease, $hook, $argument, $id): void {
            $until = time() + $seconds;

            if ($until <= $at) {
                return;
            }

            $later = self::leaseOf($argument);

            if (is_wp_error(wp_schedule_single_event($until, $hook, [$later], true))) {
                $this->logger->warning('A WP-Cron message of transport {transport} asked for more time and its lease could not be moved; it may run twice.', [
                    'transport' => \is_string($argument['transport'] ?? null) ? $argument['transport'] : '?',
                    'id' => $id,
                ]);

                return;
            }

            wp_unschedule_event($at, $hook, [$lease]);
            [$at, $lease] = [$until, $later];
        };

        $ended = $this->run($argument, $moreTime);

        if ($ended) {
            // All of them: another visit may have left one meanwhile.
            CronSupport::forgetWhatWasRead();
            $this->unscheduleLeases($hook, $id, []);
        }
    }

    /**
     * Whether a run wrote this lease, so its attempt began. The other one is
     * written with the message.
     *
     * @param array<string, mixed> $argument
     */
    private static function isOfARun(array $argument): bool
    {
        return !str_starts_with(\is_string($argument['lease'] ?? null) ? $argument['lease'] : '', self::NOT_STARTED);
    }

    /**
     * When the lease runs, if this attempt is lost: the wait that the strategy of
     * the transport says, and never before the failure period, because the
     * attempt may still be running.
     *
     * @param array<string, mixed> $argument
     */
    private function wait(string $transport, array $argument, int $redelivery): int
    {
        $next = $this->failures instanceof Closure ? ($this->failures)()->nextAttempt($transport, $argument) : null;

        return match (true) {
            $next === null => WpRedelivery::leaseDelay($redelivery),
            $next === false => WpRedelivery::FAILURE_PERIOD,
            default => max(WpRedelivery::FAILURE_PERIOD, $next['seconds']),
        };
    }

    /**
     * Runs the task and keeps its exception inside this callback.
     *
     * @param array<string, mixed>    $argument
     * @param null|Closure(int): void $moreTime
     *
     * @return bool whether the task returned
     */
    private function run(array $argument, ?Closure $moreTime = null): bool
    {
        try {
            ($this->task)()($argument, $moreTime);
        } catch (Throwable $throwable) {
            $this->logger->critical('A messenger task of transport {transport} on WP-Cron threw; its lease runs it again.', [
                'transport' => \is_string($argument['transport'] ?? null) ? $argument['transport'] : '?',
                'id' => \is_string($argument['id'] ?? null) ? $argument['id'] : '?',
                'exception' => $throwable,
            ]);

            return false;
        }

        return true;
    }

    /**
     * Sends a lease past the cap, or one whose type holds, to the failure
     * table and removes its other leases; when the table refuses it, a new lease keeps the message.
     *
     * @param array<string, mixed> $argument
     */
    private function giveUp(string $hook, string $id, array $argument, int $redelivery, string $reason): void
    {
        \assert($this->failures instanceof Closure);
        $transport = \is_string($argument['transport'] ?? null) ? $argument['transport'] : '?';

        try {
            ($this->failures)()->giveUp($transport, $argument, $reason);
        } catch (Throwable $throwable) {
            $lease = self::leaseOf(['redelivery' => $redelivery - 1] + $argument, self::isOfARun($argument));
            wp_schedule_single_event(time() + WpRedelivery::leaseDelay($redelivery), $hook, [$lease], true);
            $this->logger->critical('A WP-Cron message of transport {transport} could not reach the failure table ({reason}); a new lease keeps it.', [
                'reason' => $reason,
                'transport' => $transport,
                'id' => $id,
                'exception' => $throwable,
            ]);

            return;
        }

        $this->unscheduleLeases($hook, $id, []);
    }

    /**
     * Removes every pending lease of the message but `$keep`.
     *
     * @param array<string, mixed> $keep
     */
    private function unscheduleLeases(string $hook, string $id, array $keep): void
    {
        foreach (_get_cron_array() as $timestamp => $hooks) {
            foreach ($hooks[$hook] ?? [] as $event) {
                $argument = $event['args'][0] ?? null;

                if (\is_array($argument) && ($argument['id'] ?? null) === $id && isset($argument['lease']) && $argument !== $keep) {
                    wp_unschedule_event((int) $timestamp, $hook, [$argument]);
                }
            }
        }
    }
}
