<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Support;

use ActionScheduler;
use ActionScheduler_Action;
use Middag\WordPress\Database\WpDatabaseError;
use Middag\WordPress\Exception\WpTransportException;
use Throwable;
use wpdb;

/**
 * The one wrapper over the `as_*` functions and the Action Scheduler store
 * (WP-010, rule 32). Every call returns a value or throws: a schedule that
 * Action Scheduler answers with 0 is a {@see WpTransportException}, never a
 * silent false.
 *
 * @internal
 */
final class ActionSchedulerSupport
{
    /**
     * The private status of a failed action one runner has claimed for
     * redelivery. Action Scheduler runs only pending actions and its cleaner
     * deletes only finished ones, so it leaves this status alone.
     */
    public const string STATUS_REDELIVERING = 'middaglib-redeliver';

    /** Action Scheduler's status of an action that is running. */
    public const string STATUS_RUNNING = 'in-progress';

    /** The `admin-ajax.php` action of the async runner's loopback request. */
    private const string ASYNC_RUNNER_AJAX_ACTION = 'as_async_request_queue_runner';

    /**
     * Whether this request is the loopback of Action Scheduler's async runner,
     * outside its runner hook too (`init`, `admin_init`, `shutdown`). It reads
     * the physical request, as `ActionScheduler_AsyncRequest_QueueRunner`
     * itself does, and decides no client input: the loopback carries the
     * cookies of whoever triggered it.
     */
    public static function inAsyncRunnerLoopback(): bool
    {
        return wp_doing_ajax() && ($_REQUEST['action'] ?? null) === self::ASYNC_RUNNER_AJAX_ACTION;
    }

    /**
     * Whether the data store is ready: `as_*` calls before `init` priority 1
     * return 0.
     */
    public static function isInitialized(): bool
    {
        return class_exists(ActionScheduler::class, false) && ActionScheduler::is_initialized();
    }

    /**
     * @param list<mixed> $args
     */
    public static function enqueueAsync(string $hook, array $args, string $group): int
    {
        return self::id(static fn (): int => as_enqueue_async_action($hook, $args, $group), $hook);
    }

    /**
     * @param list<mixed> $args
     */
    public static function scheduleSingle(int $timestamp, string $hook, array $args, string $group): int
    {
        return self::id(static fn (): int => as_schedule_single_action($timestamp, $hook, $args, $group), $hook);
    }

    /**
     * @param list<mixed> $args
     */
    public static function scheduleCron(int $timestamp, string $expression, string $hook, array $args, string $group): int
    {
        return self::id(static fn (): int => as_schedule_cron_action($timestamp, $expression, $hook, $args, $group), $hook);
    }

    public static function hasScheduled(string $hook, string $group): bool
    {
        return function_exists('as_has_scheduled_action') && as_has_scheduled_action($hook, null, $group);
    }

    /**
     * Cancels the pending actions of a hook in a group, whatever their
     * arguments; with an empty hook, every pending action of the group.
     *
     * On multisite, Action Scheduler creates its tables on a site the first
     * time it runs there: a site without them has no action to cancel, so
     * nothing is queried (WP-011, "Multisite").
     */
    public static function unscheduleAll(string $hook, string $group): void
    {
        if (function_exists('as_unschedule_all_actions') && self::hasStoreTables()) {
            // Null, not []: with a hook and a group, [] matches only the actions without arguments.
            as_unschedule_all_actions($hook, null, $group);
        }
    }

    /**
     * The ids of the actions of a hook and group with a status, oldest first.
     *
     * @return list<int>
     */
    public static function actionIds(string $hook, string $group, string $status, int $limit): array
    {
        if (!function_exists('as_get_scheduled_actions')) {
            return [];
        }

        $ids = as_get_scheduled_actions([
            'hook' => $hook,
            'group' => $group,
            'status' => $status,
            'per_page' => $limit,
            'orderby' => 'date',
            'order' => 'ASC',
        ], 'ids');

        return array_values(array_map(intval(...), $ids));
    }

    /**
     * The hook and the arguments of a stored action, or null when the store
     * has no such action.
     *
     * @return null|array{hook: string, args: array<array-key, mixed>, group: string}
     */
    public static function action(int $actionId): ?array
    {
        if (!class_exists(ActionScheduler::class, false)) {
            return null;
        }

        $action = ActionScheduler::store()->fetch_action((string) $actionId);

        if (!$action instanceof ActionScheduler_Action || $action->get_hook() === '') {
            return null;
        }

        return ['hook' => $action->get_hook(), 'args' => $action->get_args(), 'group' => $action->get_group()];
    }

    /**
     * Claims a failed action for redelivery with one conditional UPDATE: of
     * the runners that see the same failed id, only the one that changes the
     * row gets true. With `$staleBefore`, it takes over instead a claim whose
     * runner stamped it before that time and died before retiring the action.
     */
    public static function claimFailed(int $actionId, ?int $staleBefore = null): bool
    {
        $wpdb = self::wpdb();
        $table = self::table($wpdb, 'actionscheduler_actions');

        $sql = $staleBefore === null
            ? $wpdb->prepare("UPDATE {$table} SET status = %s, last_attempt_gmt = %s, last_attempt_local = %s WHERE action_id = %d AND status = %s", self::STATUS_REDELIVERING, current_time('mysql', true), current_time('mysql'), $actionId, 'failed')
            : $wpdb->prepare("UPDATE {$table} SET last_attempt_gmt = %s, last_attempt_local = %s WHERE action_id = %d AND status = %s AND last_attempt_gmt < %s", current_time('mysql', true), current_time('mysql'), $actionId, self::STATUS_REDELIVERING, gmdate('Y-m-d H:i:s', $staleBefore));

        // prepare() answers null when it refuses the query, and query() must
        // never be handed that null: treat it as "nothing was updated".
        return \is_string($sql) && $wpdb->query($sql) === 1;
    }

    /**
     * Dates the last attempt of a running action `$until`, so the cleaner of
     * Action Scheduler, which marks failed an action whose last attempt is
     * older than the failure period, leaves it alone until then. It never
     * brings the date closer.
     *
     * @return bool whether the date moved: false for an action of another hook, one that no longer runs, and one already dated later
     */
    public static function extendRunning(int $actionId, string $hook, int $until): bool
    {
        $wpdb = self::wpdb();
        $table = self::table($wpdb, 'actionscheduler_actions');
        $gmt = gmdate('Y-m-d H:i:s', $until);
        $sql = $wpdb->prepare("UPDATE {$table} SET last_attempt_gmt = %s, last_attempt_local = %s WHERE action_id = %d AND hook = %s AND status = %s AND last_attempt_gmt < %s", $gmt, get_date_from_gmt($gmt), $actionId, $hook, self::STATUS_RUNNING, $gmt);

        return \is_string($sql) && $wpdb->query($sql) === 1;
    }

    /**
     * Gives a claimed action back to the failed status, for the next
     * reconcile.
     */
    public static function releaseFailed(int $actionId): void
    {
        $wpdb = self::wpdb();
        $table = self::table($wpdb, 'actionscheduler_actions');
        $sql = $wpdb->prepare("UPDATE {$table} SET status = %s WHERE action_id = %d AND status = %s", 'failed', $actionId, self::STATUS_REDELIVERING);

        if (\is_string($sql)) {
            $wpdb->query($sql);
        }
    }

    /**
     * The ids of the actions of a hook and group claimed for redelivery
     * before a time, oldest first.
     *
     * @return list<int>
     */
    public static function staleClaimIds(string $hook, string $group, int $before, int $limit): array
    {
        if ($limit <= 0) {
            return [];
        }

        // Straight from the tables: the post store of a hybrid store refuses an unknown status.
        $wpdb = self::wpdb();
        $actions = self::table($wpdb, 'actionscheduler_actions');
        $groups = self::table($wpdb, 'actionscheduler_groups');
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT a.action_id FROM {$actions} a INNER JOIN {$groups} g ON g.group_id = a.group_id WHERE a.hook = %s AND g.slug = %s AND a.status = %s AND a.last_attempt_gmt < %s ORDER BY a.action_id ASC LIMIT %d",
            $hook,
            $group,
            self::STATUS_REDELIVERING,
            gmdate('Y-m-d H:i:s', $before),
            $limit,
        ));

        return array_values(array_map(intval(...), $ids));
    }

    /**
     * Retires an action claimed for redelivery: it becomes `canceled`, so its
     * logs stay for Action Scheduler's admin screen and its cleaner removes
     * both with its retention, and `$note` joins its logs. An original that
     * is still running completes normally, where a deleted one would fail at
     * its `mark_complete()`.
     */
    public static function retire(int $actionId, string $note): void
    {
        $wpdb = self::wpdb();
        $table = self::table($wpdb, 'actionscheduler_actions');
        $sql = $wpdb->prepare("UPDATE {$table} SET status = %s WHERE action_id = %d AND status = %s", 'canceled', $actionId, self::STATUS_REDELIVERING);

        if (\is_string($sql)) {
            $wpdb->query($sql);
        }
        self::log($actionId, $note);
    }

    /**
     * Writes a line in the log of an action, which its screen shows.
     */
    public static function log(int $actionId, string $note): void
    {
        ActionScheduler::logger()->log((string) $actionId, $note);
    }

    /**
     * The first action of the hook and group whose argument names `$actionId`
     * under `$key` (`"supersedes":<id>`), whether its arguments are stored
     * whole in `args` or, past the index length, in `extended_args`.
     */
    public static function copyOf(string $hook, string $group, string $key, int $actionId): ?int
    {
        $wpdb = self::wpdb();
        $actions = self::table($wpdb, 'actionscheduler_actions');
        $groups = self::table($wpdb, 'actionscheduler_groups');
        $needle = '"' . $key . '":' . $actionId;
        $patterns = ['%' . $wpdb->esc_like($needle . ',') . '%', '%' . $wpdb->esc_like($needle . '}') . '%'];
        $id = $wpdb->get_var($wpdb->prepare(
            "SELECT a.action_id FROM {$actions} a INNER JOIN {$groups} g ON g.group_id = a.group_id WHERE a.hook = %s AND g.slug = %s AND a.action_id > %d AND ((a.extended_args IS NULL AND (a.args LIKE %s OR a.args LIKE %s)) OR a.extended_args LIKE %s OR a.extended_args LIKE %s) ORDER BY a.action_id ASC LIMIT 1",
            $hook,
            $group,
            $actionId,
            $patterns[0],
            $patterns[1],
            $patterns[0],
            $patterns[1],
        ));

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * The first log line of the action that starts with one of `$prefixes`.
     *
     * @param list<string> $prefixes
     */
    public static function logStartingWith(int $actionId, array $prefixes): ?string
    {
        if ($prefixes === []) {
            return null;
        }

        $wpdb = self::wpdb();
        $logs = self::table($wpdb, 'actionscheduler_logs');
        $likes = implode(' OR ', array_fill(0, \count($prefixes), 'message LIKE %s'));
        $values = array_map(static fn (string $prefix): string => $wpdb->esc_like($prefix) . '%', $prefixes);
        $message = $wpdb->get_var($wpdb->prepare(
            "SELECT message FROM {$logs} WHERE action_id = %d AND ({$likes}) ORDER BY log_id ASC LIMIT 1",
            $actionId,
            ...$values,
        ));

        return \is_string($message) ? $message : null;
    }

    /**
     * The status of an action, or null when it no longer exists.
     */
    public static function status(int $actionId): ?string
    {
        $wpdb = self::wpdb();
        $table = self::table($wpdb, 'actionscheduler_actions');
        $status = $wpdb->get_var($wpdb->prepare("SELECT status FROM {$table} WHERE action_id = %d", $actionId));

        return \is_string($status) ? $status : null;
    }

    /**
     * The actions of a hook and a group in every status, in the order of the ids,
     * with their arguments. Nothing when Action Scheduler is not loaded.
     *
     * @return list<array{id: int, status: string, args: string, at: int}>
     *
     * @throws WpTransportException when the table does not answer
     */
    public static function page(string $hook, string $group, int $after, int $limit): array
    {
        if (!self::isInitialized() || !self::hasStoreTables()) {
            return [];
        }

        $wpdb = self::wpdb();
        $actions = self::table($wpdb, 'actionscheduler_actions');
        $groups = self::table($wpdb, 'actionscheduler_groups');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT a.action_id, a.status, a.args, a.extended_args, a.scheduled_date_gmt, a.last_attempt_gmt FROM {$actions} a INNER JOIN {$groups} g ON g.group_id = a.group_id WHERE a.hook = %s AND g.slug = %s AND a.action_id > %d ORDER BY a.action_id ASC LIMIT %d",
            $hook,
            $group,
            $after,
            $limit,
        ), ARRAY_A);

        if (!\is_array($rows) || $wpdb->last_error !== '') {
            throw new WpTransportException('The table of Action Scheduler did not answer.', 0, WpDatabaseError::cause($wpdb));
        }

        return array_values(array_map(static fn (array $row): array => [
            'id' => (int) $row['action_id'],
            'status' => (string) $row['status'],
            // A long argument is in the second column, and the first has its hash.
            'args' => (string) ($row['extended_args'] ?: $row['args']),
            // A date that never was is all zeros.
            'at' => max(0, (int) strtotime($row['last_attempt_gmt'] . ' UTC')) ?: max(0, (int) strtotime($row['scheduled_date_gmt'] . ' UTC')),
        ], $rows));
    }

    /**
     * Removes an action that ended, with its log. A `failed` one did not end: its
     * message is delivered again.
     *
     * @return null|bool false when it did not end, or runs again, and null when it was no longer there
     *
     * @throws WpTransportException when the table does not answer
     */
    public static function forget(int $actionId): ?bool
    {
        $wpdb = self::wpdb();
        $table = self::table($wpdb, 'actionscheduler_actions');
        $sql = $wpdb->prepare("DELETE FROM {$table} WHERE action_id = %d AND status IN ('complete', 'canceled')", $actionId);
        $removed = \is_string($sql) ? $wpdb->query($sql) : false;

        if ($removed === false) {
            throw new WpTransportException(sprintf('The action %d could not be removed.', $actionId), 0, WpDatabaseError::cause($wpdb));
        }

        if ($removed !== 1) {
            $there = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$table} WHERE action_id = %d", $actionId));

            if ($wpdb->last_error !== '') {
                throw new WpTransportException('The table of Action Scheduler did not answer.', 0, WpDatabaseError::cause($wpdb));
            }

            return $there === null ? null : false;
        }

        // As the store of Action Scheduler says it: its logger removes the log.
        HookSupport::doAction('action_scheduler_deleted_action', $actionId);

        return true;
    }

    /**
     * Whether the current site has the actions table of Action Scheduler's
     * database store. Off multisite, or without `$wpdb`, it answers true and
     * leaves the decision to Action Scheduler.
     */
    private static function hasStoreTables(): bool
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;

        if (!NetworkSupport::isMultisite() || !$wpdb instanceof wpdb) {
            return true;
        }

        $table = $wpdb->prefix . 'actionscheduler_actions';

        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));

        // lower_case_table_names may answer the name in another case.
        return \is_string($found) && strtolower($found) === strtolower($table);
    }

    private static function wpdb(): wpdb
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;

        if (!$wpdb instanceof wpdb) {
            throw new WpTransportException('Action Scheduler needs the global $wpdb.');
        }

        return $wpdb;
    }

    /**
     * The name Action Scheduler registers on $wpdb for one of its tables.
     */
    private static function table(wpdb $wpdb, string $name): string
    {
        $table = $wpdb->{$name} ?? null;

        if (!\is_string($table) || $table === '') {
            throw new WpTransportException(sprintf('The Action Scheduler table "%s" is not registered on $wpdb.', $name));
        }

        return $table;
    }

    /**
     * @param callable(): int $schedule
     */
    private static function id(callable $schedule, string $hook): int
    {
        try {
            $id = $schedule();
        } catch (Throwable $throwable) {
            throw new WpTransportException(sprintf('Action Scheduler refused to schedule "%s": %s', $hook, $throwable::class), 0, $throwable);
        }

        if ($id <= 0) {
            throw new WpTransportException(sprintf('Action Scheduler returned no action id for "%s".', $hook));
        }

        return $id;
    }
}
