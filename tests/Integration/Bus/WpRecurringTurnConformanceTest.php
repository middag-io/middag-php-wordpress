<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Bus;

use Middag\Framework\Bus\Conformance\RecurringTurnConformanceTestCase;
use Middag\Framework\Bus\Contract\RecurringTurnInterface;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use Middag\WordPress\Bus\WpRecurringTurn;
use Middag\WordPress\Database\WpNamedLock;
use Middag\WordPress\Tests\Integration\EndsAConnection;
use wpdb;

/**
 * WP-010, rule 28: the turn over the real named lock of the database, with a
 * second connection as the other process.
 *
 * @internal
 */
final class WpRecurringTurnConformanceTest extends RecurringTurnConformanceTestCase
{
    use EndsAConnection;

    protected function createTurn(): RecurringTurnInterface
    {
        return new WpRecurringTurn('acme');
    }

    protected function whileAnotherProcessRuns(RecurringCommandDeclaration $declaration, callable $meanwhile): void
    {
        global $wpdb;

        $process = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $process->set_prefix($wpdb->prefix);
        self::assertTrue((new WpNamedLock($process, (new WpRecurringTurn('acme'))->lockName($declaration)))->take());

        try {
            $meanwhile();
        } finally {
            self::endConnection($process);
        }
    }
}
