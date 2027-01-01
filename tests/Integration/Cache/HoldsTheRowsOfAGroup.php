<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Cache;

use Middag\WordPress\Tests\Integration\EndsAConnection;
use wpdb;

/**
 * Another connection holds the rows of a cache group, as a process that did not end its
 * transaction does. Who wants to change one waits, for 1 second here, and is refused.
 */
trait HoldsTheRowsOfAGroup
{
    use EndsAConnection;

    private ?wpdb $other = null;

    private string $wait = '';

    /**
     * @param string $end how the names of the rows end; every row of the group when empty
     */
    private function holdTheRowsOf(string $group, string $end = ''): void
    {
        global $wpdb;

        $this->startTheOther();
        $names = $wpdb->get_col($wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
            '%' . $wpdb->esc_like('_' . $group . '_') . '%' . $wpdb->esc_like($end),
        ));
        self::assertNotSame([], $names, 'The other connection holds no row.');
        // Only the rows, and not the places next to them, where another value would enter.
        $this->other->query('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->other->query('START TRANSACTION');

        // One by one: a search by a part of the name holds every row that it reads.
        foreach ($names as $name) {
            $this->other->get_var($this->other->prepare("SELECT option_id FROM {$wpdb->options} WHERE option_name = %s FOR UPDATE", $name));
        }
    }

    /**
     * Every row of a table, and the room for a new one.
     */
    private function holdTheTable(string $table): void
    {
        $this->startTheOther();
        $this->other->query('START TRANSACTION');
        self::assertNotSame([], $this->other->get_col("SELECT * FROM {$table} FOR UPDATE"));
    }

    private function startTheOther(): void
    {
        global $wpdb;

        $this->wait = (string) $wpdb->get_var('SELECT @@SESSION.innodb_lock_wait_timeout');
        $wpdb->query('SET SESSION innodb_lock_wait_timeout = 1');
        $wpdb->suppress_errors(true);
        $this->other = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    }

    private function letTheRowsGo(): void
    {
        global $wpdb;

        if (!$this->other instanceof wpdb) {
            return;
        }

        $this->other->query('ROLLBACK');
        self::endConnection($this->other);
        $this->other = null;
        $wpdb->suppress_errors(false);
        $wpdb->query('SET SESSION innodb_lock_wait_timeout = ' . (int) $this->wait);
    }
}
