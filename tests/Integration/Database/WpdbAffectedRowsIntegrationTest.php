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

use Middag\Framework\Persistence\Query\QueryBuilder;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use mysqli;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use wpdb;

/**
 * The affected-row count of execute() beyond the framework kit: a DML
 * statement that starts with a comment, the changed-rows reading of MySQL and
 * MariaDB, and the host limit of a connection opened with
 * MYSQLI_CLIENT_FOUND_ROWS (the MYSQL_CLIENT_FLAGS constant of wp-config.php).
 *
 * @internal
 */
#[CoversClass(WpdbConnectionAdapter::class)]
final class WpdbAffectedRowsIntegrationTest extends TestCase
{
    private wpdb $wpdb;

    private WpdbConnectionAdapter $adapter;

    private string $table;

    protected function setUp(): void
    {
        parent::setUp();

        $wpdb = $GLOBALS['wpdb'];
        self::assertInstanceOf(wpdb::class, $wpdb);
        $this->wpdb = $wpdb;

        $this->adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));
        $this->table = $this->adapter->dialect()->table('middaglib_it_counts');
        $this->adapter->execute(sprintf('DROP TABLE IF EXISTS %s', $this->table));
        $this->adapter->execute(sprintf(
            'CREATE TABLE %s (id INT NOT NULL PRIMARY KEY, name VARCHAR(32) NOT NULL, claimed_at INT NULL) ENGINE=InnoDB',
            $this->table,
        ));

        foreach ([1, 2, 3] as $id) {
            $this->adapter->execute(sprintf('INSERT INTO %s (id, name) VALUES (?, ?)', $this->table), [$id, 'n' . $id]);
        }
    }

    protected function tearDown(): void
    {
        $this->adapter->execute(sprintf('DROP TABLE IF EXISTS %s', $this->table));
        parent::tearDown();
    }

    /**
     * wpdb::query() returns the affected rows only for SQL that starts with
     * INSERT, REPLACE, UPDATE or DELETE; for anything else it returns the
     * rows read, 0 here. The adapter reads the count from the connection.
     */
    #[Test]
    public function aDmlStatementThatStartsWithACommentReturnsItsAffectedRows(): void
    {
        self::assertSame(2, $this->adapter->execute(sprintf('/* bump */ UPDATE %s SET name = ? WHERE id >= ?', $this->table), ['bumped', 2]));
        self::assertSame(1, $this->adapter->execute(sprintf("-- one\nDELETE FROM %s WHERE id = ?", $this->table), [3]));
        self::assertSame(0, $this->adapter->execute(sprintf('/* none */ DELETE FROM %s WHERE id = ?', $this->table), [99]));
    }

    #[Test]
    public function anUpdateThatChangesNothingAffectsNoRow(): void
    {
        self::assertSame(0, $this->adapter->execute(sprintf('UPDATE %s SET name = ? WHERE id = ?', $this->table), ['n1', 1]));
        self::assertSame(1, $this->adapter->execute(sprintf('UPDATE %s SET name = ? WHERE id = ?', $this->table), ['other', 1]));
    }

    /**
     * The server counts the rows a copying ALTER TABLE or a CREATE TABLE ...
     * SELECT copied; the contract names 0 for DDL, and wpdb::query() answers
     * true for both.
     */
    #[Test]
    public function aDdlStatementThatCopiesRowsReturnsZero(): void
    {
        $copy = $this->table . '_copy';

        try {
            self::assertSame(0, $this->adapter->execute(sprintf('ALTER TABLE %s MODIFY name VARCHAR(64) NOT NULL, ALGORITHM=COPY', $this->table)));
            self::assertSame(3, mysqli_affected_rows($this->wpdb->dbh), 'The server counted the copied rows.');
            self::assertSame(0, $this->adapter->execute(sprintf('CREATE TABLE %s SELECT * FROM %s', $copy, $this->table)));
            self::assertSame(3, mysqli_affected_rows($this->wpdb->dbh), 'The server counted the copied rows.');
        } finally {
            $this->adapter->execute(sprintf('DROP TABLE IF EXISTS %s', $copy));
        }
    }

    /**
     * wpdb::query() tells DDL by a keyword at the start followed by
     * whitespace: a DDL statement that starts with a comment, or has a
     * comment right after its keyword, comes back as the rows read (0) while
     * the connection holds the rows the copy counted. The adapter reads the
     * first keyword after whitespace and comments and returns 0.
     */
    #[Test]
    public function aDdlStatementThatWpdbDoesNotRecogniseStillReturnsZero(): void
    {
        $copy = $this->table . '_copy';

        try {
            self::assertSame(0, $this->wpdb->query(sprintf('/* raw */ ALTER TABLE %s MODIFY name VARCHAR(40) NOT NULL, ALGORITHM=COPY', $this->table)), 'wpdb reads the statement as a read of no row.');
            self::assertSame(3, mysqli_affected_rows($this->wpdb->dbh), 'The server counted the copied rows.');

            foreach ([
                sprintf('/* m */ CREATE TABLE %s SELECT * FROM %s', $copy, $this->table),
                sprintf("-- x\nALTER TABLE %s MODIFY name VARCHAR(48) NOT NULL, ALGORITHM=COPY", $this->table),
                sprintf('/* x */ ALTER TABLE %s MODIFY name VARCHAR(56) NOT NULL, ALGORITHM=COPY', $this->table),
                sprintf('ALTER/**/TABLE %s MODIFY name VARCHAR(64) NOT NULL, ALGORITHM=COPY', $this->table),
            ] as $ddl) {
                self::assertSame(0, $this->adapter->execute($ddl), $ddl);
                self::assertSame(3, mysqli_affected_rows($this->wpdb->dbh), 'The server counted the copied rows: ' . $ddl);
            }

            self::assertSame(['c' => '3'], $this->adapter->fetch(sprintf('SELECT COUNT(*) AS c FROM %s', $copy)));
            self::assertSame(1, $this->adapter->execute(sprintf('/* m */ UPDATE %s SET name = ? WHERE id = ?', $copy), ['changed', 1]), 'DML after a comment keeps its count.');
        } finally {
            $this->adapter->execute(sprintf('DROP TABLE IF EXISTS %s', $copy));
        }
    }

    /**
     * OPTIMIZE, ANALYZE and REPAIR are not DDL: they answer with a status
     * result set, read with fetchAll().
     */
    #[Test]
    public function aTableMaintenanceStatementAnswersWithAStatusResultSet(): void
    {
        foreach (['OPTIMIZE', 'ANALYZE', 'REPAIR'] as $statement) {
            $rows = $this->adapter->fetchAll(sprintf('%s TABLE %s', $statement, $this->table));

            self::assertNotSame([], $rows, $statement);
            self::assertSame(strtolower($statement), $rows[0]['Op'] ?? null, $statement);
        }
    }

    /**
     * The count of an upsert is the driver's: ON DUPLICATE KEY UPDATE counts
     * 1 for an inserted row, 2 for an updated row and 0 for a row left
     * unchanged; REPLACE counts 1 for a new row plus 1 for each row it
     * deleted.
     */
    #[Test]
    public function anUpsertCountsAsTheDriverReports(): void
    {
        $upsert = sprintf('INSERT INTO %s (id, name) VALUES (?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name)', $this->table);

        self::assertSame(1, $this->adapter->execute($upsert, [4, 'n4']), 'Inserted.');
        self::assertSame(2, $this->adapter->execute($upsert, [4, 'other']), 'Updated.');
        self::assertSame(0, $this->adapter->execute($upsert, [4, 'other']), 'Unchanged.');

        $replace = sprintf('REPLACE INTO %s (id, name) VALUES (?, ?)', $this->table);

        self::assertSame(1, $this->adapter->execute($replace, [5, 'n5']), 'New row.');
        self::assertSame(2, $this->adapter->execute($replace, [5, 'other']), 'One row deleted, one inserted.');
    }

    /**
     * A site whose wp-config.php sets MYSQL_CLIENT_FLAGS with
     * MYSQLI_CLIENT_FOUND_ROWS opens the wpdb connection in found-rows mode:
     * an UPDATE then reports the rows it matched, an unchanged row included.
     * That is a host configuration the adapter passes through, as the
     * framework contract allows. A guarded claim still affects its row once,
     * because its guard leaves the claimed row unmatched, and
     * updateOrInsert() decides by exists(), not by the count.
     */
    #[Test]
    public function aFoundRowsConnectionReportsMatchedRowsAndAGuardedClaimStillHolds(): void
    {
        self::assertSame(0, $this->adapter->execute(sprintf('UPDATE %s SET name = ? WHERE id = ?', $this->table), ['n1', 1]), 'The site connection reports changed rows.');

        // The connection is swapped on the one wpdb of the site: a second
        // wpdb object would leave its own placeholder filter on `query`.
        $link = $this->foundRowsConnection();
        $site = $this->wpdb->dbh;
        $this->wpdb->dbh = $link;

        try {
            self::assertSame(1, $this->adapter->execute(sprintf('UPDATE %s SET name = ? WHERE id = ?', $this->table), ['n1', 1]), 'Found rows: an unchanged row is reported as matched.');

            $claim = sprintf('UPDATE %s SET claimed_at = :now WHERE id = :id AND claimed_at IS NULL', $this->table);
            self::assertSame(1, $this->adapter->execute($claim, ['now' => 1000, 'id' => 2]), 'The first claim affects the row.');
            self::assertSame(0, $this->adapter->execute($claim, ['now' => 2000, 'id' => 2]), 'The second claim affects no row.');

            self::assertTrue(QueryBuilder::on($this->adapter, 'middaglib_it_counts')->updateOrInsert(['id' => 3], ['name' => 'n3']));
            self::assertSame(['c' => '3'], $this->adapter->fetch(sprintf('SELECT COUNT(*) AS c FROM %s', $this->table)));
        } finally {
            $this->wpdb->dbh = $site;
            $link->close();
        }

        self::assertSame(0, $this->adapter->execute(sprintf('UPDATE %s SET name = ? WHERE id = ?', $this->table), ['n1', 1]));
    }

    private function foundRowsConnection(): mysqli
    {
        $host = $this->wpdb->parse_db_host((string) DB_HOST);
        self::assertIsArray($host);
        [$hostname, $port, $socket] = $host;

        $link = mysqli_init();
        if (!$link instanceof mysqli || !mysqli_real_connect($link, (string) $hostname, (string) DB_USER, (string) DB_PASSWORD, (string) DB_NAME, $port === null ? null : (int) $port, $socket, MYSQLI_CLIENT_FOUND_ROWS)) {
            throw new RuntimeException('The found-rows connection could not be opened.');
        }

        $link->set_charset('utf8mb4');

        return $link;
    }
}
