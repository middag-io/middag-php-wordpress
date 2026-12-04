<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Database;

use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * @internal
 */
#[CoversClass(WpdbConnectionAdapter::class)]
final class WpdbDeleteRefusesEmptyConditionsTest extends TestCase
{
    #[Test]
    public function deleteWithEmptyConditionsThrowsAndRunsNoQuery(): void
    {
        $wpdb = new wpdb();
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        try {
            $adapter->delete('items', []);
            self::fail('delete() with empty conditions must be refused.');
        } catch (MiddagPersistenceException) {
            self::assertSame([], $wpdb->calls, 'No query may reach wpdb.');
        }
    }

    #[Test]
    public function deleteWithConditionsStillRuns(): void
    {
        $wpdb = new wpdb();
        (new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, '')))->delete('items', ['id' => 3]);

        self::assertSame('delete', $wpdb->calls[0]['method']);
        self::assertSame(['wp_items', ['id' => 3], null], $wpdb->calls[0]['args']);
    }
}
