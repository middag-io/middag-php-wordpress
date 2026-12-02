<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Cron;

use Middag\WordPress\Cron\Contract\JobSchedulerInterface;
use Middag\WordPress\Support\CronSupport;

/**
 * Pure WP-Cron job driver — the zero-dependency fallback.
 *
 * Enqueues each job as a `wp_schedule_single_event` at the current timestamp,
 * so it runs on the next cron spawn. WP-Cron is a pseudo-cron (it only fires
 * on traffic unless a real system cron drives `wp-cron.php`), gives no retry,
 * no claiming and no admin UI — production hosts that need those guarantees
 * should run Action Scheduler ({@see ActionSchedulerDriver}).
 *
 * What this driver guarantees on its own: the event is scheduled once, and
 * {@see enqueue()} returns false when WordPress refuses it, including an
 * identical hook and arguments already scheduled within the next ten minutes.
 * It does not retry, and it does not detect an event that was scheduled but
 * never ran; a caller that needs either has to track delivery itself.
 *
 * @api
 */
final class WpCronDriver implements JobSchedulerInterface
{
    public function enqueue(string $hook, array $args = []): bool
    {
        return CronSupport::scheduleSingleEvent(time(), $hook, $args);
    }
}
