<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Database;

use wpdb;

/**
 * A named lock of the database server, taken without waiting.
 *
 * The server keeps it while the connection lives, however long a statement or
 * a handler takes, and frees it when the process dies, so nothing is left
 * behind to expire. It belongs to the connection: taking it again on the same
 * one answers that it is held by it, and each take needs its release.
 *
 * A named lock is of the whole server and has 64 characters at most, so its
 * name is a hash of the database, as the server names it, the options table
 * with its prefix, and the name given here.
 *
 * @internal
 */
final readonly class WpNamedLock
{
    private const string NAME = "CONCAT('middaglib_', LEFT(SHA2(CONCAT(DATABASE(), '.', %s), 256), 40))";

    public function __construct(private wpdb $wpdb, private string $name) {}

    /**
     * True when this connection holds the lock now, false only when another
     * one does, and null when the database answers nothing: it has no named
     * locks, and the caller decides without one.
     */
    public function take(): ?bool
    {
        $answer = $this->ask('SELECT GET_LOCK(' . self::NAME . ', 0)');

        return $answer === null ? null : $answer !== '0';
    }

    public function release(): void
    {
        $this->ask('SELECT RELEASE_LOCK(' . self::NAME . ')');
    }

    /**
     * @param literal-string $statement
     */
    private function ask(string $statement): ?string
    {
        $suppressed = $this->wpdb->suppress_errors(true);

        try {
            return $this->wpdb->get_var($this->wpdb->prepare($statement, $this->wpdb->options . '.' . $this->name));
        } finally {
            $this->wpdb->suppress_errors($suppressed);
        }
    }
}
