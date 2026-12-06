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
use Middag\WordPress\Exception\WpTransportException;
use Throwable;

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
     */
    public static function unscheduleAll(string $hook, string $group): void
    {
        if (function_exists('as_unschedule_all_actions')) {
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

    public static function delete(int $actionId): void
    {
        ActionScheduler::store()->delete_action((string) $actionId);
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
