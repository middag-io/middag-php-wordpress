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

/**
 * Where WordPress runs a recurring declaration (WP-010, rules 24 and 25).
 *
 * @api
 */
enum WpScheduleTarget: string
{
    /** A cron expression, as an Action Scheduler cron action. */
    case ActionSchedulerCron = 'action_scheduler_cron';

    /** A calendar frequency, as one pending Action Scheduler single action at a time. */
    case ActionSchedulerChain = 'action_scheduler_chain';

    /** A fixed frequency of 60 seconds or more, as a WP-Cron event on a registered interval. */
    case WpCronInterval = 'wp_cron_interval';

    public function needsActionScheduler(): bool
    {
        return $this !== self::WpCronInterval;
    }
}
