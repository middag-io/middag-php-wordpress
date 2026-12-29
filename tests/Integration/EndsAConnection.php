<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration;

use wpdb;

/**
 * Ends the connection that stands for another process. PHP closes its side and does
 * not wait, and the server lets the named locks go only when it ends the session: a
 * test that asks for one right after may still find it taken. So the end is waited
 * for in the list of the sessions, and not in the lock, which is what a test checks.
 */
trait EndsAConnection
{
    private static function endConnection(wpdb $process): void
    {
        global $wpdb;

        $session = (int) $process->get_var('SELECT CONNECTION_ID()');
        // prepare() of the other connection added this filter.
        remove_filter('query', [$process, 'remove_placeholder_escape'], 0);
        $process->close();
        $end = microtime(true) + 30;

        while (in_array((string) $session, $wpdb->get_col('SHOW FULL PROCESSLIST'), true)) {
            self::assertLessThan($end, microtime(true), 'The server did not end the other session.');
            usleep(1_000);
        }
    }
}
