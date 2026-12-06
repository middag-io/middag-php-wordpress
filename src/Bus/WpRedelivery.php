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

use Middag\Framework\Logging\ErrorLogFallbackLogger;
use Middag\WordPress\Exception\WpTransportException;
use Middag\WordPress\Support\ActionSchedulerSupport;
use Psr\Log\LoggerInterface;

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
 * `min(60 * 2 ** redelivery, 86400)` seconds, then deletes the failed action,
 * so it is redelivered once. A claim whose runner died before the delete is
 * taken over by a reconcile after the failure period: the copy may then
 * exist twice, which is at least once, never lost. On WP-Cron the lease of {@see WpCronLease} is
 * the redelivery; {@see park()} and {@see unpark()} keep the pending events of
 * an inactive plugin out of WP-Cron's reach.
 *
 * @internal
 */
final readonly class WpRedelivery
{
    /** Action Scheduler's default `action_scheduler_failure_period`. */
    public const int FAILURE_PERIOD = 300;

    public const int MAX_DELAY = 86400;

    public const string PARKED_OPTION_SUFFIX = '_messenger_parked';

    private LoggerInterface $logger;

    public function __construct(
        private string $component,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new ErrorLogFallbackLogger();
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
     * group: what failed while the product was inactive or did not boot, and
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

        $argument = array_values($action['args'])[0] ?? null;

        if (!\is_array($argument) || !\is_string($argument['id'] ?? null)) {
            $this->logger->error('A failed messenger action of {component} carries no message argument; it is deleted.', ['component' => $this->component, 'action_id' => $actionId]);
            ActionSchedulerSupport::delete($actionId);

            return false;
        }

        $redelivery = \is_int($argument['redelivery'] ?? null) ? $argument['redelivery'] : 0;
        $copy = ['origin' => WpActionSchedulerTransport::ORIGIN_ACTION_SCHEDULER, 'redelivery' => $redelivery + 1] + $argument;
        unset($copy['lease']);

        try {
            ActionSchedulerSupport::scheduleSingle(time() + self::delay($redelivery), $hook, [$copy], $this->component);
        } catch (WpTransportException $wpTransportException) {
            $this->logger->critical('The redelivery of a failed messenger action of {component} was not scheduled; the next reconcile tries again.', [
                'component' => $this->component,
                'action_id' => $actionId,
                'exception' => $wpTransportException,
            ]);
            ActionSchedulerSupport::releaseFailed($actionId);

            return false;
        }

        ActionSchedulerSupport::delete($actionId);

        return true;
    }
}
