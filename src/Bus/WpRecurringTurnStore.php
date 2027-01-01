<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Bus;

use Middag\Framework\Bus\Contract\RecurringTurnStoreInterface;
use Middag\WordPress\Database\WpDatabaseError;
use Middag\WordPress\Exception\WpTransportException;
use Middag\WordPress\Support\GlobalsSupport;
use wpdb;

/**
 * The turn of a recurring command whose run is in a queue (WP-010, rule 28): one
 * option of the site for each declaration that has a run there.
 *
 * It reads and writes the table itself. `get_option()` answers from the cache of
 * the request, or from an object cache, and would not see what another process
 * wrote.
 *
 * @internal
 */
final readonly class WpRecurringTurnStore implements RecurringTurnStoreInterface
{
    public const string INFIX = '_recurring_turn_';

    public function __construct(private string $component) {}

    public function get(string $id): ?string
    {
        $wpdb = self::wpdb();
        $kept = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $this->name($id)));

        if ($wpdb->last_error !== '') {
            throw self::failure($wpdb);
        }

        return \is_string($kept) ? $kept : null;
    }

    public function swap(string $id, ?string $from, ?string $to): bool
    {
        if ($from === $to) {
            // MySQL counts no row for a write that changes nothing.
            return $this->get($id) === $from;
        }

        $wpdb = self::wpdb();
        $sql = match (true) {
            $from === null => $wpdb->prepare("INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $wpdb->options, $this->name($id), $to),
            $to === null => $wpdb->prepare('DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, $this->name($id), $from),
            default => $wpdb->prepare('UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, $to, $this->name($id), $from),
        };
        $changed = \is_string($sql) ? $wpdb->query($sql) : false;

        if ($changed === false) {
            throw self::failure($wpdb);
        }

        return $changed === 1;
    }

    /**
     * Removes every turn of the plugin in the current site.
     */
    public static function clear(string $component): void
    {
        $wpdb = GlobalsSupport::wpdb();

        if (!$wpdb instanceof wpdb) {
            return;
        }

        $sql = $wpdb->prepare('DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like($component . self::INFIX) . '%');

        if (\is_string($sql)) {
            $wpdb->query($sql);
        }
    }

    private function name(string $id): string
    {
        return $this->component . self::INFIX . $id;
    }

    private static function wpdb(): wpdb
    {
        $wpdb = GlobalsSupport::wpdb();

        if (!$wpdb instanceof wpdb) {
            throw new WpTransportException('The turn of a recurring command needs the global $wpdb.');
        }

        return $wpdb;
    }

    private static function failure(wpdb $wpdb): WpTransportException
    {
        return new WpTransportException('The turn of a recurring command was not read or written: the options table did not answer.', 0, WpDatabaseError::cause($wpdb));
    }
}
