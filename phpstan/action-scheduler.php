<?php

declare(strict_types=1);

/**
 * PHPStan-only stub for the Action Scheduler API the adapter calls
 * (`Support\ActionSchedulerSupport`, WP-010).
 *
 * php-stubs/wordpress-stubs covers WordPress core only; Action Scheduler is a
 * separate library (bundled with WooCommerce) so its global functions and
 * classes are unknown to a standalone static analysis. This file is listed
 * under `scanFiles` in .phpstan.neon — parsed for symbols, never executed, so
 * it carries no runtime weight and never collides with the real definitions.
 * Signatures follow Action Scheduler 3.9.3.
 *
 * @see https://actionscheduler.org/api/
 */

/**
 * @param array<int, mixed> $args
 */
function as_enqueue_async_action(string $hook, array $args = [], string $group = '', bool $unique = false, int $priority = 10): int
{
    return 0;
}

/**
 * @param array<int, mixed> $args
 */
function as_schedule_single_action(int $timestamp, string $hook, array $args = [], string $group = '', bool $unique = false, int $priority = 10): int
{
    return 0;
}

/**
 * @param array<int, mixed> $args
 */
function as_schedule_cron_action(int $timestamp, string $schedule, string $hook, array $args = [], string $group = '', bool $unique = false, int $priority = 10): int
{
    return 0;
}

/**
 * @param null|array<int, mixed> $args
 */
function as_unschedule_all_actions(string $hook, ?array $args = [], string $group = ''): void {}

/**
 * @param null|array<int, mixed> $args
 */
function as_has_scheduled_action(string $hook, ?array $args = null, string $group = ''): bool
{
    return false;
}

/**
 * @param array<string, mixed> $args
 *
 * @return array<int|string, mixed>
 */
function as_get_scheduled_actions(array $args = [], string $return_format = 'OBJECT'): array
{
    return [];
}

class ActionScheduler_Action
{
    public function get_hook(): string
    {
        return '';
    }

    /**
     * @return array<array-key, mixed>
     */
    public function get_args(): array
    {
        return [];
    }

    public function get_group(): string
    {
        return '';
    }
}

abstract class ActionScheduler_Store
{
    abstract public function fetch_action(string $action_id): ?ActionScheduler_Action;

    abstract public function delete_action(string $action_id): void;
}

abstract class ActionScheduler_Logger
{
    abstract public function log(string $action_id, string $message, ?DateTime $date = null): string;
}

abstract class ActionScheduler
{
    public static function is_initialized(?string $function_name = null): bool
    {
        return false;
    }

    public static function store(): ActionScheduler_Store
    {
        throw new LogicException('stub');
    }

    public static function logger(): ActionScheduler_Logger
    {
        throw new LogicException('stub');
    }
}
