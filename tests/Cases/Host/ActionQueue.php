<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Host;

use ActionScheduler;
use ActionScheduler_QueueRunner;
use wpdb;

/**
 * The real Action Scheduler, with one job at a time, and with the time of a case.
 *
 * It reads the clock of the machine, so the time goes by in the other way: what
 * is written in its table, and in the table of what failed, gets older.
 */
final class ActionQueue
{
    /** @param int $period how long a job may run before Action Scheduler takes its worker as gone */
    public static function listen(CaseKernel $kernel, int $period): void
    {
        $kernel->hook('action_scheduler_queue_runner_batch_size', static fn (): int => 1);
        $kernel->hook('action_scheduler_maximum_execution_time_likely_to_be_exceeded', static fn (): bool => true);
        $kernel->hook('action_scheduler_failure_period', static fn (): int => $period);
        // A worker that is gone keeps its place until then, and the others go on.
        $kernel->hook('action_scheduler_queue_runner_concurrent_batches', static fn (): int => 10);
    }

    /** A worker: one turn of the runner, which looks first for what the others lost. */
    public static function work(): void
    {
        ActionScheduler_QueueRunner::instance()->run('the case');
    }

    /** @return list<string> the jobs that a worker would take now, by the reservation of Action Scheduler, which goes back */
    public static function due(): array
    {
        $store = ActionScheduler::store();
        $claim = $store->stake_claim(100);

        try {
            return array_values(array_filter(array_map(
                static fn (int|string $id): ?string => json_decode($store->fetch_action($id)->get_args()[0]['body'] ?? '', true)['id'] ?? null,
                $claim->get_actions(),
            )));
        } finally {
            $store->release_claim($claim);
        }
    }

    public static function wait(int $seconds): void
    {
        $database = self::database();

        foreach (['scheduled_date_gmt', 'scheduled_date_local', 'last_attempt_gmt', 'last_attempt_local'] as $column) {
            $database->query("UPDATE {$database->prefix}actionscheduler_actions SET {$column} = DATE_SUB({$column}, INTERVAL {$seconds} SECOND) WHERE {$column} > '1000-01-01'");
        }

        $database->query("UPDATE {$database->prefix}actionscheduler_claims SET date_created_gmt = DATE_SUB(date_created_gmt, INTERVAL {$seconds} SECOND)");

        if ($database->get_var("SHOW TABLES LIKE '{$database->prefix}proof\\_messenger\\_failures'") !== null) {
            $database->query("UPDATE {$database->prefix}proof_messenger_failures SET available_at = GREATEST(0, CAST(available_at AS SIGNED) - {$seconds}), claimed_until = GREATEST(0, CAST(claimed_until AS SIGNED) - {$seconds})");
        }
    }

    /**
     * The actions of the plugin, the newest first, with the seconds from now.
     *
     * @return list<array{id: int, status: string, argument: array<string, mixed>, due: int, began: int}>
     */
    public static function actions(string $group = 'proof'): array
    {
        $database = self::database();
        $rows = $database->get_results($database->prepare(
            "SELECT a.action_id, a.status, COALESCE(NULLIF(a.extended_args, ''), a.args) AS args,
                TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), a.scheduled_date_gmt) AS due, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), a.last_attempt_gmt) AS began
            FROM {$database->prefix}actionscheduler_actions a JOIN {$database->prefix}actionscheduler_groups g ON g.group_id = a.group_id
            WHERE g.slug = %s ORDER BY a.action_id DESC",
            $group,
        ), ARRAY_A);

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['action_id'],
            'status' => $row['status'],
            'argument' => json_decode((string) $row['args'], true)[0] ?? [],
            'due' => (int) $row['due'],
            'began' => (int) $row['began'],
        ], $rows);
    }

    /** @return list<array<string, string>> what waits for a person, the newest first */
    public static function failures(): array
    {
        $database = self::database();

        return $database->get_results("SELECT * FROM {$database->prefix}proof_messenger_failures ORDER BY id DESC", ARRAY_A);
    }

    private static function database(): wpdb
    {
        return Site::database();
    }
}
