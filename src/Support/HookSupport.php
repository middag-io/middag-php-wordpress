<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Support;

/**
 * Thin wrapper over WordPress's hook/filter functions.
 *
 * The adapter registers behavior through this seam instead of calling
 * `add_action`/`add_filter`/`apply_filters` directly, so the platform coupling
 * lives in one place. Every method is a no-op (or returns the unfiltered value)
 * when the WordPress function is absent, which keeps boot-time and CLI paths
 * predictable before the hooks API is loaded.
 *
 * @api
 */
final class HookSupport
{
    /**
     * Register an action callback.
     *
     * @api
     */
    public static function addAction(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): void
    {
        if (!function_exists('add_action')) {
            // @codeCoverageIgnoreStart
            return;
            // @codeCoverageIgnoreEnd
        }

        add_action($hook, $callback, $priority, $acceptedArgs);
    }

    /**
     * Broadcast an action to registered callbacks.
     *
     * @api
     */
    public static function doAction(string $hook, mixed ...$args): void
    {
        if (!function_exists('do_action')) {
            // @codeCoverageIgnoreStart
            return;
            // @codeCoverageIgnoreEnd
        }

        // A caller may pass named arguments; WordPress takes positional ones only.
        do_action($hook, ...array_values($args));
    }

    /**
     * Remove a previously registered action callback.
     *
     * Returns false when the hooks API is unavailable or when WordPress did
     * not find the callback at the given priority.
     *
     * @api
     */
    public static function removeAction(string $hook, callable $callback, int $priority = 10): bool
    {
        if (!function_exists('remove_action')) {
            // @codeCoverageIgnoreStart
            return false;
            // @codeCoverageIgnoreEnd
        }

        return remove_action($hook, $callback, $priority);
    }

    /**
     * Remove a previously registered filter or action callback at a priority.
     *
     * @api
     */
    public static function removeFilter(string $hook, callable $callback, int $priority = 10): bool
    {
        if (!function_exists('remove_filter')) {
            // @codeCoverageIgnoreStart
            return false;
            // @codeCoverageIgnoreEnd
        }

        return remove_filter($hook, $callback, $priority);
    }

    /**
     * The action or filter WordPress is running, or false outside one.
     *
     * @api
     */
    public static function currentAction(): false|string
    {
        if (!function_exists('current_action')) {
            // @codeCoverageIgnoreStart
            return false;
            // @codeCoverageIgnoreEnd
        }

        return current_action();
    }

    /**
     * Register a filter callback.
     *
     * @api
     */
    public static function addFilter(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): void
    {
        if (!function_exists('add_filter')) {
            // @codeCoverageIgnoreStart
            return;
            // @codeCoverageIgnoreEnd
        }

        add_filter($hook, $callback, $priority, $acceptedArgs);
    }

    /**
     * Apply registered filters to a value, returning it unchanged when the
     * filters API is unavailable.
     *
     * @api
     */
    public static function applyFilters(string $hook, mixed $value, mixed ...$args): mixed
    {
        if (!function_exists('apply_filters')) {
            // @codeCoverageIgnoreStart
            return $value;
            // @codeCoverageIgnoreEnd
        }

        // A caller may pass named arguments; WordPress takes positional ones only.
        return apply_filters($hook, $value, ...array_values($args));
    }
}
