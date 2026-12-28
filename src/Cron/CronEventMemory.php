<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Cron;

use Middag\WordPress\Cron\Enum\CronInterval;

/**
 * What the code of a plugin last asked for each event of its
 * {@see CronRegistrar}: one option per component, `hook => interval`.
 *
 * WordPress keeps only the recurrence an event has now, which cannot tell a
 * change of the code from a change somebody made on the site. This does: the
 * registrar moves an event only when the code asks for another interval than
 * the last time. The uninstall reads it to find the plugin's events, whose
 * hook names are free, with no container.
 *
 * @internal
 */
final readonly class CronEventMemory
{
    public const string OPTION_SUFFIX = '_cron_events';

    public function __construct(private string $component) {}

    /**
     * @return array<string, string> the interval value the code last asked for, by hook
     */
    public function all(): array
    {
        $stored = get_option($this->component . self::OPTION_SUFFIX, []);
        $events = [];

        foreach (\is_array($stored) ? $stored : [] as $hook => $interval) {
            if (\is_string($interval)) {
                $events[(string) $hook] = $interval;
            }
        }

        return $events;
    }

    /**
     * Add or replace the entries of `$events`; the others stay, because a
     * plugin may build more than one registrar.
     *
     * @param array<string, string> $events
     */
    public function remember(array $events): void
    {
        $known = $this->all();
        $next = array_replace($known, $events);

        if ($next !== $known) {
            update_option($this->component . self::OPTION_SUFFIX, $next, true);
        }
    }

    /**
     * Remove every event of the component from WP-Cron, and the option: the
     * remembered hooks, whatever their recurrence is now, and an event of a
     * release that remembered nothing, found by the interval keys that only
     * this component uses. Runs on uninstall, without the container.
     */
    public function removeEvents(): void
    {
        $hooks = array_fill_keys(array_keys($this->all()), true);
        $keys = array_map(fn (CronInterval $interval): string => $interval->scheduleKey($this->component), CronInterval::cases());

        foreach (_get_cron_array() as $scheduled) {
            foreach ($scheduled as $hook => $events) {
                foreach ($events as $event) {
                    if (\in_array($event['schedule'] ?? false, $keys, true)) {
                        $hooks[$hook] = true;
                    }
                }
            }
        }

        foreach (array_keys($hooks) as $hook) {
            wp_unschedule_hook((string) $hook);
        }

        delete_option($this->component . self::OPTION_SUFFIX);
    }
}
