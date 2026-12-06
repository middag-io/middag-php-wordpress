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
use Middag\Framework\Logging\ErrorLogFallbackLogger;
use Psr\Log\LoggerInterface;

/**
 * The lease of a message sent on the WP-Cron fallback (WP-010, rules 6 and 12).
 *
 * `wp-cron.php` removes an event before it runs the hook, so a run that dies
 * would lose its message. Each attempt therefore leaves a lease: the same
 * argument with `redelivery + 1` and a `lease` token, scheduled after
 * {@see WpRedelivery::leaseDelay()}. The lease is renewed before the task is
 * built, removed when the task returns, and left when the task rethrows or
 * the process dies, so it runs as the next attempt. An id runs at most once
 * per process: a lease that was due in the same cron run as its original is
 * skipped.
 *
 * @internal
 */
final class WpCronLease
{
    /** @var array<string, true> the ids this process already ran */
    private array $ran = [];

    private readonly LoggerInterface $logger;

    /**
     * @param Closure(): WpMessengerTask $task the service closure of the task
     */
    public function __construct(
        private readonly string $component,
        private readonly Closure $task,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new ErrorLogFallbackLogger();
    }

    /**
     * @param array<string, mixed> $argument
     */
    public function __invoke(array $argument): void
    {
        $id = $argument['id'] ?? null;

        if (!\is_string($id)) {
            ($this->task)()($argument);

            return;
        }

        if (isset($this->ran[$id])) {
            return;
        }

        $this->ran[$id] = true;
        $hook = WpMessengerHooks::hookFor($this->component);
        $redelivery = \is_int($argument['redelivery'] ?? null) ? $argument['redelivery'] : 0;
        $lease = self::leaseOf($argument);
        $at = time() + WpRedelivery::leaseDelay($redelivery);
        $scheduled = wp_schedule_single_event($at, $hook, [$lease], true);

        if (is_wp_error($scheduled)) {
            $this->logger->critical('The WP-Cron lease of a message of transport {transport} could not be scheduled; the message did not run.', [
                'transport' => \is_string($argument['transport'] ?? null) ? $argument['transport'] : '?',
                'id' => $id,
            ]);

            return;
        }

        $this->unscheduleLeases($hook, $id, $lease);

        ($this->task)()($argument);

        wp_unschedule_event($at, $hook, [$lease]);
    }

    /**
     * The lease of an attempt: the next attempt of the same message.
     *
     * @param array<string, mixed> $argument
     *
     * @return array<string, mixed>
     */
    public static function leaseOf(array $argument): array
    {
        $redelivery = \is_int($argument['redelivery'] ?? null) ? $argument['redelivery'] : 0;

        // A token, not a flag: WP-Cron drops an event equal to one scheduled
        // within ten minutes, so each lease must differ from the previous one.
        return ['redelivery' => $redelivery + 1, 'lease' => bin2hex(random_bytes(4))] + $argument;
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
