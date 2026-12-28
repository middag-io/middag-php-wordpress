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

use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\WordPress\Support\ActionSchedulerSupport;
use Middag\WordPress\Support\UserSupport;

/**
 * WordPress user context resolver.
 *
 * Resolves the current user ID via {@see UserSupport::currentUserId()}.
 * Returns null when no user is authenticated, and also where no user asked for
 * the work, whoever WordPress has authenticated there:
 *
 * - WP-CLI (`WP_CLI`), `--user` included: a command that must act as a user
 *   dispatches with an explicit `UserContextStamp`;
 * - a WP-Cron run (`wp_doing_cron()`);
 * - Action Scheduler's queue runner (`action_scheduler_run_queue`);
 * - the whole loopback request of Action Scheduler's async runner
 *   (`admin-ajax.php` with `action=as_async_request_queue_runner`), its `init`,
 *   `admin_init` and `shutdown` included: it carries the cookies of whoever
 *   triggered it, so WordPress authenticates that user;
 * - an Action Scheduler action being processed, by any runner (WP-Cron, the
 *   async request, `wp action-scheduler run`, the admin list table's "Run").
 *   This relies on the runner extending `ActionScheduler_Abstract_QueueRunner`.
 *
 * Without this, a message dispatched in such a run would carry another
 * person's id and be handled as them. Another library's loopback that
 * forwards the cookies is not detected: whoever dispatches there passes an
 * explicit `UserContextStamp`. The return type is the narrowing the port
 * allows (`?int`): a WordPress user id is always an integer, so a `string` arm
 * would be unreachable.
 *
 * Public surface: the consumer's composition root registers this concrete for
 * the framework `UserContextResolverInterface` — this adapter ships no container
 * builder, so whoever boots the plugin names the class.
 *
 * @api
 */
final class WpUserContext implements UserContextResolverInterface
{
    /** The class whose `process_action()` every Action Scheduler runner calls. */
    private const string ACTION_SCHEDULER_RUNNER = 'ActionScheduler_Abstract_QueueRunner';

    public function getCurrentUserId(): ?int
    {
        if ($this->onTheCli() || wp_doing_cron() || doing_action('action_scheduler_run_queue') || ActionSchedulerSupport::inAsyncRunnerLoopback() || $this->processingAnAction()) {
            return null;
        }

        $userId = UserSupport::currentUserId();

        return $userId > 0 ? $userId : null;
    }

    /**
     * Always null: WordPress has no "act as another user". A plugin that adds
     * it to the site signs the person in as the other one, and WordPress does
     * not tell who is behind; a plugin of yours that does it binds its own
     * resolver.
     */
    public function getImpersonation(): null
    {
        return null;
    }

    private function onTheCli(): bool
    {
        return \defined('WP_CLI') && \constant('WP_CLI') === true;
    }

    /**
     * Whether an Action Scheduler action is being processed: a runner's
     * `process_action()` is on the call stack. Action Scheduler has no state
     * that says so, and a runner outside WP-Cron and the async request
     * (`wp action-scheduler run`, the admin list table) fires no hook around it.
     */
    private function processingAnAction(): bool
    {
        if (!class_exists(self::ACTION_SCHEDULER_RUNNER, false)) {
            return false;
        }

        foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if ($frame['function'] === 'process_action' && isset($frame['class']) && is_a($frame['class'], self::ACTION_SCHEDULER_RUNNER, true)) {
                return true;
            }
        }

        return false;
    }
}
