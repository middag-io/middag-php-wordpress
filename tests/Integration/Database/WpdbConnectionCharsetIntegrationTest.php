<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Database;

use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Exception\WordPressDatabaseException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * The charset check of SQL with parameters reads the charset of the mysqli
 * connection: wpdb::set_charset() changes the connection and leaves
 * $wpdb->charset, the configured name, as it was.
 *
 * @internal
 */
#[CoversClass(WpdbConnectionAdapter::class)]
final class WpdbConnectionCharsetIntegrationTest extends TestCase
{
    private const string SQL = "SELECT ? AS `caf\u{e9}`";

    #[Test]
    public function aCharsetSetOnTheConnectionIsTheOneChecked(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertInstanceOf(wpdb::class, $wpdb);
        self::assertSame('utf8mb4', $wpdb->charset);

        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));
        self::assertSame(['café' => '1'], $adapter->fetch(self::SQL, [1]), 'utf8mb4: a non-ASCII identifier is accepted.');

        try {
            $wpdb->set_charset($wpdb->dbh, 'gbk');
            self::assertSame('gbk', (string) $wpdb->get_var('SELECT @@character_set_client'));
            self::assertSame('utf8mb4', $wpdb->charset, 'wpdb::set_charset() leaves the configured name.');

            try {
                $adapter->fetch(self::SQL, [1]);
                self::fail('A byte above 0x7F outside a quoted run must be refused on a GBK connection.');
            } catch (WordPressDatabaseException $wordPressDatabaseException) {
                self::assertStringContainsString('A byte above 0x7F outside a quoted string is refused', $wordPressDatabaseException->getMessage());
            }
        } finally {
            $wpdb->set_charset($wpdb->dbh, $wpdb->charset, $wpdb->collate);
        }

        self::assertSame('utf8mb4', (string) $wpdb->get_var('SELECT @@character_set_client'));
    }
}
