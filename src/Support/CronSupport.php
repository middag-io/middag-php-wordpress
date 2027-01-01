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

use wpdb;

/**
 * Thin wrapper over WordPress's WP-Cron scheduling functions.
 *
 * Isolates `wp_next_scheduled`/`wp_schedule_event`/`wp_unschedule_event` behind
 * a small seam so the cron registrar never touches the globals directly. Each
 * method degrades to a safe "not scheduled / nothing to do" result when the
 * cron API is absent.
 *
 * @internal
 */
final class CronSupport
{
    /**
     * Makes each change of the events start from what is there now. WordPress keeps
     * all of them in one option, reads it once in a process and writes it whole: a
     * process that read it long ago, `wp-cron.php` included, takes away what another
     * one scheduled meanwhile. Between the reading and the write a moment is left.
     * `wp_reschedule_event()` needs no filter: it writes through `wp_schedule_event()`.
     */
    public static function readBeforeEachWrite(): void
    {
        HookSupport::addFilter('pre_schedule_event', self::beforeAWrite(...), PHP_INT_MAX);
        HookSupport::addFilter('pre_unschedule_event', self::beforeAWrite(...), PHP_INT_MAX);
        HookSupport::addFilter('pre_clear_scheduled_hook', self::beforeAWrite(...), PHP_INT_MAX);
        HookSupport::addFilter('pre_unschedule_hook', self::beforeAWrite(...), PHP_INT_MAX);
    }

    /**
     * @internal the filter of {@see readBeforeEachWrite()}; an answer means that somebody else keeps the events
     */
    public static function beforeAWrite(mixed $answer = null): mixed
    {
        if ($answer === null) {
            self::forgetWhatWasRead();
        }

        return $answer;
    }

    /**
     * The next reading of the events is of what is there now. In the cache of a
     * process, only the events are read again. A persistent object cache is of every
     * process, and this one may have old values of the other options: writing them
     * there would undo what another one saved, so the whole entry goes instead.
     */
    public static function forgetWhatWasRead(): void
    {
        if (!wp_using_ext_object_cache() && self::readTheEventsAgain()) {
            return;
        }

        CacheSupport::delete('alloptions', 'options');
        CacheSupport::delete('cron', 'options');
    }

    /**
     * Next scheduled UNIX timestamp for a hook, or false when not scheduled
     * (or the cron API is unavailable).
     *
     * @param list<mixed> $args
     */
    public static function nextScheduled(string $hook, array $args = []): false|int
    {
        if (!function_exists('wp_next_scheduled')) {
            // @codeCoverageIgnoreStart
            return false;
            // @codeCoverageIgnoreEnd
        }

        return wp_next_scheduled($hook, $args);
    }

    /**
     * The recurrence key of the next event of a hook; false when nothing is
     * scheduled, or when it runs once.
     */
    public static function recurrence(string $hook): false|string
    {
        if (!function_exists('wp_get_schedule')) {
            // @codeCoverageIgnoreStart
            return false;
            // @codeCoverageIgnoreEnd
        }

        return wp_get_schedule($hook);
    }

    /**
     * Schedule a recurring event. Returns false when scheduling fails or the
     * cron API is unavailable.
     *
     * @param list<mixed> $args
     */
    public static function scheduleEvent(int $timestamp, string $recurrence, string $hook, array $args = []): bool
    {
        if (!function_exists('wp_schedule_event')) {
            // @codeCoverageIgnoreStart
            return false;
            // @codeCoverageIgnoreEnd
        }

        return wp_schedule_event($timestamp, $recurrence, $hook, $args);
    }

    /**
     * Schedule a one-off event. Returns false when scheduling fails or the
     * cron API is unavailable.
     *
     * WP-Cron suppresses a duplicate single event when an identical hook+args
     * pair is already scheduled within the next ten minutes; callers that need
     * per-job identity must make $args distinct per job.
     *
     * @param list<mixed> $args
     */
    public static function scheduleSingleEvent(int $timestamp, string $hook, array $args = []): bool
    {
        if (!function_exists('wp_schedule_single_event')) {
            // @codeCoverageIgnoreStart
            return false;
            // @codeCoverageIgnoreEnd
        }

        return wp_schedule_single_event($timestamp, $hook, $args);
    }

    /**
     * Unschedule a single occurrence of an event. Returns false when the cron
     * API is unavailable.
     *
     * @param list<mixed> $args
     */
    public static function unscheduleEvent(int $timestamp, string $hook, array $args = []): bool
    {
        if (!function_exists('wp_unschedule_event')) {
            // @codeCoverageIgnoreStart
            return false;
            // @codeCoverageIgnoreEnd
        }

        return wp_unschedule_event($timestamp, $hook, $args);
    }

    /**
     * Unschedule every event of a hook. Returns the number unscheduled, 0 when
     * there was none or the cron API is unavailable.
     */
    public static function clearScheduledHook(string $hook): int
    {
        if (!function_exists('wp_clear_scheduled_hook')) {
            // @codeCoverageIgnoreStart
            return 0;
            // @codeCoverageIgnoreEnd
        }

        $cleared = wp_clear_scheduled_hook($hook);

        return \is_int($cleared) ? $cleared : 0;
    }

    /**
     * @return bool false when they are not among the options that this process read, or the database does not answer
     */
    private static function readTheEventsAgain(): bool
    {
        $options = CacheSupport::get('alloptions', 'options');
        $wpdb = GlobalsSupport::wpdb();

        if (!\is_array($options) || !isset($options['cron']) || !$wpdb instanceof wpdb) {
            return false;
        }

        $events = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM %i WHERE option_name = 'cron'", $wpdb->options));

        return \is_string($events) && CacheSupport::set('alloptions', ['cron' => $events] + $options, 'options');
    }
}
