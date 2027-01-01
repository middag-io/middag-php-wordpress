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

use Closure;
use wpdb;

/**
 * The server ends the connection of WordPress, which then finds nothing where the
 * server was. After `template_redirect` WordPress goes on with no connection.
 */
trait LosesTheDatabase
{
    /** @var null|array{string, int, null|int} the host, the tries and the count of `template_redirect` */
    private ?array $kept = null;

    private function loseTheDatabase(): void
    {
        global $wpdb, $wp_actions;

        $session = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
        $killer = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $killer->query("KILL {$session}");
        self::endConnectionOf($killer);
        $this->kept = [...self::ofWpdb(static fn (wpdb $wpdb): array => [$wpdb->dbhost, $wpdb->reconnect_retries]), $wp_actions['template_redirect'] ?? null];
        self::ofWpdb(static function (wpdb $wpdb): array {
            $wpdb->dbhost = '127.0.0.1:1';
            $wpdb->reconnect_retries = 1;

            return [];
        });
        $wp_actions['template_redirect'] = 1;
        // PHP warns that it finds no server, and that is what is asked for.
        set_error_handler(static fn (): bool => true, E_WARNING);
    }

    private function bringTheDatabaseBack(): void
    {
        global $wpdb, $wp_actions;

        if ($this->kept === null) {
            return;
        }

        [$host, $tries, $redirected] = $this->kept;
        $this->kept = null;
        restore_error_handler();
        self::ofWpdb(static function (wpdb $wpdb) use ($host, $tries): array {
            $wpdb->dbhost = $host;
            $wpdb->reconnect_retries = $tries;

            return [];
        });

        if ($redirected === null) {
            unset($wp_actions['template_redirect']);
        } else {
            $wp_actions['template_redirect'] = $redirected;
        }

        self::assertTrue($wpdb->db_connect(false));
    }

    private static function endConnectionOf(wpdb $process): void
    {
        remove_filter('query', [$process, 'remove_placeholder_escape'], 0);
        $process->close();
    }

    /**
     * @param Closure(wpdb): array<mixed> $work
     *
     * @return array<mixed>
     */
    private static function ofWpdb(Closure $work): array
    {
        return Closure::bind($work, null, wpdb::class)($GLOBALS['wpdb']);
    }
}
