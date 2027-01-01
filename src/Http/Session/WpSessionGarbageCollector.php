<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Session;

use InvalidArgumentException;
use JsonException;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\WordPress\Runtime\WpGlobals;

/**
 * The sweep of one component's expired session records (WP-013).
 *
 * WordPress deletes expired transients only when they are read and by a daily
 * event that wp-admin schedules, so a site that rarely loads wp-admin keeps
 * them; the logged-in rows of sessions WordPress ended in bulk are never read
 * again. `Kernel::activate()` schedules {@see self::hook()} daily and
 * `Kernel::deactivate()` clears it. It is a system callback: it reads no
 * request input.
 *
 * @internal
 */
final readonly class WpSessionGarbageCollector
{
    /** The prefix of the sweep's action; the sanitized component name follows. */
    public const string HOOK_PREFIX = 'middaglib_session_gc_';

    public function __construct(private HostComponentContextInterface $component) {}

    /**
     * The action of a component's sweep, for the lifecycle entries that run
     * without a container.
     */
    public static function hookFor(string $componentName): string
    {
        return self::HOOK_PREFIX . sanitize_key($componentName);
    }

    /**
     * The WordPress action the sweep runs on.
     */
    public function hook(): string
    {
        return self::hookFor($this->component->componentName());
    }

    /**
     * Deletes the component's expired session records and returns how many.
     *
     * Logged-in rows are read in `umeta_id` order, `$batch` per query, and a
     * row whose `exp` has passed, or that is not a record, is deleted with
     * `delete_metadata_by_mid()`. Expired anonymous transients are deleted as
     * `delete_expired_transients()` does; under an external object cache that
     * step does nothing, the cache evicts by its own rules.
     */
    public function collect(int $batch = 500): int
    {
        if ($batch < 1) {
            throw new InvalidArgumentException('The batch size is at least 1.');
        }

        return $this->remove($batch, time());
    }

    /**
     * Deletes every session record of the component, expired or not, and returns
     * how many: the uninstall of the plugin. The anonymous ones are of the current
     * site, and the logged-in ones of the whole network, where the user meta is.
     * Under an external object cache the anonymous ones expire by themselves.
     */
    public function removeAll(int $batch = 500): int
    {
        return $this->remove(max(1, $batch), PHP_INT_MAX);
    }

    private function remove(int $batch, int $until): int
    {
        return $this->collectLoggedIn($batch, $until) + (wp_using_ext_object_cache() ? 0 : $this->collectAnonymous($batch, $until));
    }

    private function collectLoggedIn(int $batch, int $until): int
    {
        $wpdb = WpGlobals::wpdb();
        $like = $wpdb->esc_like(WpSessionStorage::META_PREFIX . WpSessionStorage::componentHash($this->component->componentName()) . '_') . '%';
        $after = 0;
        $deleted = 0;

        do {
            $sql = $wpdb->prepare("SELECT umeta_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key LIKE %s AND umeta_id > %d ORDER BY umeta_id ASC LIMIT %d", $like, $after, $batch);
            $rows = \is_string($sql) ? $wpdb->get_results($sql, ARRAY_A) : [];
            $rows = \is_array($rows) ? $rows : [];

            foreach ($rows as $row) {
                $id = (int) ($row['umeta_id'] ?? 0);
                $after = max($after, $id);

                if ($this->expired($row['meta_value'] ?? null, $until) && delete_metadata_by_mid('user', $id)) {
                    ++$deleted;
                }
            }
        } while (\count($rows) === $batch);

        return $deleted;
    }

    private function collectAnonymous(int $batch, int $until): int
    {
        $wpdb = WpGlobals::wpdb();
        $prefix = '_transient_timeout_';
        $like = $wpdb->esc_like($prefix . WpSessionStorage::TRANSIENT_PREFIX . WpSessionStorage::componentHash($this->component->componentName()) . '_') . '%';
        $after = 0;
        $deleted = 0;

        do {
            $sql = $wpdb->prepare("SELECT option_id, option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d AND option_id > %d ORDER BY option_id ASC LIMIT %d", $like, $until, $after, $batch);
            $rows = \is_string($sql) ? $wpdb->get_results($sql, ARRAY_A) : [];
            $rows = \is_array($rows) ? $rows : [];

            foreach ($rows as $row) {
                $after = max($after, (int) ($row['option_id'] ?? 0));
                $name = substr((string) ($row['option_name'] ?? ''), \strlen($prefix));

                if ($name !== '' && delete_transient($name)) {
                    ++$deleted;
                }
            }
        } while (\count($rows) === $batch);

        return $deleted;
    }

    private function expired(mixed $value, int $now): bool
    {
        if (!\is_string($value)) {
            return true;
        }

        try {
            $record = json_decode($value, true, 64, \JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return true;
        }

        return !\is_array($record) || !\is_int($record['exp'] ?? null) || $record['exp'] <= $now;
    }
}
