<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Database;

use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Exception\WordPressDatabaseException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use wpdb;

/**
 * DDL commits the open transaction implicitly, so `execute()` refuses it
 * inside a boundary; and once the server ended the transaction, a write
 * would run in autocommit, so every write is refused until the outermost
 * boundary ends.
 *
 * @internal
 */
final class WpdbWriteInEndedTransactionTest extends TestCase
{
    #[Test]
    #[DataProvider('ddl')]
    public function ddlIsRefusedInsideABoundary(string $sql): void
    {
        $wpdb = new wpdb();
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        try {
            $adapter->transaction(static function (WpdbConnectionAdapter $connection) use ($sql): void {
                $connection->execute($sql);
            });
            self::fail('DDL ran inside a transaction boundary.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('DDL', $wordPressDatabaseException->getMessage());
        }

        self::assertSame(['START TRANSACTION', 'SAVEPOINT wp_adapter_sp_0', 'ROLLBACK TO SAVEPOINT wp_adapter_sp_0', 'ROLLBACK'], $wpdb->sent);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ddl(): iterable
    {
        yield 'create' => ['CREATE TABLE wp_x (id INT)'];

        yield 'alter' => ['ALTER TABLE wp_t ADD b INT'];

        yield 'drop' => ['DROP TABLE wp_x'];

        yield 'truncate' => ['TRUNCATE TABLE wp_t'];

        yield 'rename' => ['RENAME TABLE wp_t TO wp_u'];

        yield 'after a comment' => ['/* note */ create table wp_x (id INT)'];

        yield 'after a version-gated comment the server may skip' => ['/*!99999 SELECT 1 */ DROP TABLE wp_x'];
    }

    #[Test]
    #[DataProvider('endsTheTransaction')]
    public function aStatementThatEndsTheTransactionIsRefusedInsideABoundary(string $sql): void
    {
        // Transaction control and the statements the server commits the open
        // transaction before: run inside a boundary, the work before them
        // would be committed or rolled back behind the boundary's back.
        $wpdb = new wpdb();
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        try {
            $adapter->transaction(static function (WpdbConnectionAdapter $connection) use ($sql): void {
                $connection->execute($sql);
            });
            self::fail('A statement that ends the transaction ran inside a boundary.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('ends the open transaction', $wordPressDatabaseException->getMessage());
        }

        self::assertSame(['START TRANSACTION', 'SAVEPOINT wp_adapter_sp_0', 'ROLLBACK TO SAVEPOINT wp_adapter_sp_0', 'ROLLBACK'], $wpdb->sent);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function endsTheTransaction(): iterable
    {
        yield 'commit' => ['COMMIT'];

        yield 'commit work' => ['commit work'];

        yield 'rollback' => ['ROLLBACK'];

        yield 'rollback to a savepoint' => ['ROLLBACK TO SAVEPOINT wp_adapter_sp_0'];

        yield 'release a savepoint' => ['RELEASE SAVEPOINT wp_adapter_sp_0'];

        yield 'begin' => ['BEGIN'];

        yield 'start transaction' => ['START TRANSACTION'];

        yield 'xa' => ["XA START 'x'"];

        yield 'set autocommit' => ['SET autocommit = 1'];

        yield 'set session autocommit' => ['SET @@session.autocommit = 1'];

        yield 'set autocommit after another variable' => ['SET @a = 1, autocommit = 1'];

        yield 'set password' => ["SET PASSWORD = 'x'"];

        yield 'lock tables' => ['LOCK TABLES wp_t WRITE'];

        yield 'unlock tables' => ['UNLOCK TABLES'];

        yield 'optimize' => ['OPTIMIZE TABLE wp_t'];

        yield 'analyze' => ['ANALYZE TABLE wp_t'];

        yield 'repair' => ['REPAIR TABLE wp_t'];

        yield 'flush' => ['FLUSH TABLES'];

        yield 'grant' => ['GRANT SELECT ON wp_t TO x'];

        yield 'revoke' => ['REVOKE SELECT ON wp_t FROM x'];

        yield 'reset' => ['RESET QUERY CACHE'];

        yield 'load index' => ['LOAD INDEX INTO CACHE wp_t'];

        yield 'cache index' => ['CACHE INDEX wp_t IN hot'];

        yield 'install' => ["INSTALL PLUGIN x SONAME 'x.so'"];

        yield 'uninstall' => ['UNINSTALL PLUGIN x'];

        yield 'after a comment' => ['/* note */ rollback'];

        yield 'in an executable comment' => ['/*!50000 COMMIT */'];

        yield 'set autocommit in backticks' => ['SET `autocommit` = 1'];

        yield 'set session autocommit in backticks' => ['SET SESSION `autocommit` = 1'];

        yield 'set @@autocommit in backticks' => ['SET @@`autocommit` = 1'];

        yield 'set @@session.autocommit in backticks' => ['SET @@session.`autocommit` = 1'];

        yield 'set @@session.autocommit with the scope in backticks' => ['SET @@`session`.autocommit = 1'];

        yield 'set autocommit in double quotes (ANSI_QUOTES)' => ['SET "autocommit" = 1'];

        yield 'set autocommit in backticks with no space' => ['SET`autocommit`=1'];

        yield 'set autocommit in double quotes with no space (ANSI_QUOTES)' => ['SET"autocommit"=1'];

        yield 'if' => ['IF 1 THEN COMMIT; END IF'];

        yield 'if with ddl' => ['if 1 then create table z (a int); end if'];

        yield 'begin not atomic' => ['BEGIN NOT ATOMIC COMMIT; END'];

        yield 'label' => ['lbl: BEGIN NOT ATOMIC COMMIT; END'];

        yield 'label in backticks' => ['`lbl`: LOOP COMMIT; LEAVE lbl; END LOOP'];

        yield 'label after a comment' => ['/* x */ lbl : WHILE 1 DO COMMIT; END WHILE'];

        yield 'label with a non-ASCII letter' => ['ação: BEGIN NOT ATOMIC COMMIT; END'];

        yield 'label that is one non-ASCII letter' => ['é: LOOP COMMIT; END LOOP'];

        yield 'label in backticks with a non-ASCII letter' => ['`ação`: BEGIN NOT ATOMIC COMMIT; END'];

        yield 'label in double quotes with a non-ASCII letter (ANSI_QUOTES)' => ['"ação": BEGIN NOT ATOMIC COMMIT; END'];

        yield 'label with a non-ASCII letter before ddl' => ['etapa_ç: BEGIN NOT ATOMIC CREATE TABLE z (a INT); END'];

        yield 'while' => ['WHILE 1 DO COMMIT; END WHILE'];

        yield 'case' => ['CASE WHEN 1 THEN COMMIT; END CASE'];

        yield 'loop' => ['LOOP COMMIT; END LOOP'];

        yield 'repeat' => ['REPEAT COMMIT; UNTIL 1 END REPEAT'];

        yield 'for' => ['FOR i IN 1..2 DO COMMIT; END FOR'];

        yield 'check table' => ['CHECK TABLE wp_t'];

        yield 'import table' => ["IMPORT TABLE FROM '/tmp/t.sdi'"];

        yield 'stop replica' => ['STOP REPLICA'];

        yield 'stop slave' => ['STOP SLAVE'];

        yield 'start replica' => ['START REPLICA'];

        yield 'start slave' => ['START SLAVE'];

        yield 'change replication source' => ["CHANGE REPLICATION SOURCE TO SOURCE_HOST = 'x'"];

        yield 'change master' => ["CHANGE MASTER TO MASTER_HOST = 'x'"];

        yield 'backup stage' => ['BACKUP STAGE START'];

        yield 'shutdown' => ['SHUTDOWN'];

        yield 'call' => ['CALL p()'];

        yield 'execute' => ['EXECUTE s'];

        yield 'execute immediate' => ["EXECUTE IMMEDIATE 'COMMIT'"];

        yield 'after a version-gated comment the server skips' => ['/*!99999 SELECT 1 */ COMMIT'];

        yield 'after a version-gated comment with no space' => ['/*!99999 SELECT 1*/COMMIT'];

        yield 'after a MariaDB comment that MySQL skips' => ['/*M!999999 SELECT 1 */ COMMIT'];

        yield 'after a MariaDB comment with no version' => ['/*M! SELECT 1 */ ROLLBACK'];

        yield 'a compound statement after a version-gated comment' => ['/*!99999 SELECT 1 */ IF 1 THEN COMMIT; END IF'];

        yield 'an Oracle-mode anonymous block' => ['DECLARE a INT; BEGIN COMMIT; END'];

        yield 'an Oracle-mode label' => ['<<lbl>> BEGIN COMMIT; END'];
    }

    #[Test]
    #[DataProvider('adapterSavepointNames')]
    public function aSavepointWithAnAdapterNameIsRefusedInsideABoundary(string $sql): void
    {
        // A SAVEPOINT that reuses a name of the adapter replaces its
        // savepoint: the rollback of a failed nested boundary would then
        // undo only the work after it, and keep the work before it.
        $wpdb = new wpdb();
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        try {
            $adapter->transaction(static function (WpdbConnectionAdapter $connection) use ($sql): void {
                $connection->execute($sql);
            });
            self::fail('A savepoint with a name of the adapter ran inside a boundary.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('reserved by the adapter', $wordPressDatabaseException->getMessage());
        }

        self::assertSame(['START TRANSACTION', 'SAVEPOINT wp_adapter_sp_0', 'ROLLBACK TO SAVEPOINT wp_adapter_sp_0', 'ROLLBACK'], $wpdb->sent);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function adapterSavepointNames(): iterable
    {
        yield 'the outermost savepoint' => ['SAVEPOINT wp_adapter_sp_0'];

        yield 'a nested savepoint' => ['SAVEPOINT wp_adapter_sp_1'];

        yield 'in another case' => ['savepoint WP_ADAPTER_SP_2'];

        yield 'in backticks' => ['SAVEPOINT `wp_adapter_sp_1`'];

        yield 'in double quotes (ANSI_QUOTES)' => ['SAVEPOINT "wp_adapter_sp_1"'];

        yield 'in backticks with no space' => ['SAVEPOINT`wp_adapter_sp_1`'];

        yield 'in double quotes with no space (ANSI_QUOTES)' => ['SAVEPOINT"wp_adapter_sp_1"'];

        yield 'after a comment' => ['/* x */ SAVEPOINT wp_adapter_sp_1'];

        yield 'after a version-gated comment the server skips' => ['/*!99999 SELECT 1 */ SAVEPOINT wp_adapter_sp_1'];
    }

    #[Test]
    #[DataProvider('doesNotEndTheTransaction')]
    public function aStatementThatDoesNotEndTheTransactionRunsInsideABoundary(string $sql): void
    {
        $wpdb = new wpdb();
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        $adapter->transaction(static function (WpdbConnectionAdapter $connection) use ($sql): void {
            $connection->execute($sql);
        });

        self::assertContains($sql, $wpdb->sent);
        self::assertSame('COMMIT', $wpdb->sent[array_key_last($wpdb->sent)]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function doesNotEndTheTransaction(): iterable
    {
        yield 'a word that starts with a keyword' => ['UPDATE wp_t SET a = 1 WHERE committed = 0'];

        yield 'a column named like a keyword' => ['UPDATE wp_t SET commit = 1'];

        yield 'a variable' => ['SET @a = 1'];

        yield 'a variable named like autocommit' => ['SET @autocommit_note = 1'];

        yield 'load data' => ["LOAD DATA INFILE 'x' INTO TABLE wp_t"];

        yield 'a user variable named autocommit' => ['SET @autocommit = 1'];

        yield 'a user variable named autocommit with no space' => ['SET@autocommit=1'];

        yield 'another variable in backticks with no space' => ["SET`sql_mode`=''"];

        yield 'a non-ASCII column with no label' => ['UPDATE wp_t SET ação = 1'];

        yield 'a string named like autocommit' => ["SET @a = 'autocommit'"];

        yield 'a column named autocommit outside a set' => ['UPDATE wp_t SET note = 1 WHERE `autocommit` = 0'];

        yield 'a column named like a compound keyword' => ['UPDATE wp_t SET `if` = 1, `loop` = 2'];

        yield 'a time literal with a colon' => ["UPDATE wp_t SET a = '10:00' WHERE b = 1"];

        yield 'prepare' => ["PREPARE s FROM 'SELECT 1'"];

        yield 'do' => ['DO 1'];

        yield 'a keyword after a dash comment' => ["-- ROLLBACK\nUPDATE wp_t SET a = 1"];

        yield 'a write in a version-gated comment' => ['/*!50000 UPDATE wp_t SET a = 1 */'];

        yield 'a write after an executable comment every server runs' => ['/*! SELECT 1 */ UPDATE wp_t SET a = 1'];

        yield 'a write after a version-gated comment' => ['/*!50000 SET @a = 1 */ UPDATE wp_t SET a = 1'];

        yield 'a shift in a write' => ['UPDATE wp_t SET a = a << 1'];

        yield 'a savepoint of the work' => ['SAVEPOINT mine'];

        yield "a savepoint named like the adapter's" => ['SAVEPOINT wp_adapter_sp_1b'];
    }

    #[Test]
    public function aStatementThatEndsTheTransactionRunsOutsideABoundary(): void
    {
        $wpdb = new wpdb();
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        $adapter->execute('OPTIMIZE TABLE wp_t');

        self::assertSame(['OPTIMIZE TABLE wp_t'], $wpdb->sent);
    }

    #[Test]
    public function ddlRunsOutsideABoundary(): void
    {
        $wpdb = new wpdb();
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        self::assertSame(0, $adapter->execute('CREATE TABLE wp_x (id INT)'));
        self::assertSame(['CREATE TABLE wp_x (id INT)'], $wpdb->sent);
    }

    #[Test]
    public function noWriteRunsAfterTheServerEndedTheTransaction(): void
    {
        $wpdb = new class extends wpdb {
            public function query(string $query): bool|int
            {
                if ($this->answers($query, $answer)) {
                    return $answer;
                }

                parent::query($query);
                $this->last_error = str_starts_with($query, 'ROLLBACK TO') ? 'SAVEPOINT wp_adapter_sp_1 does not exist' : '';

                return $this->last_error === '' ? 1 : false;
            }
        };
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));
        $refused = [];

        try {
            $adapter->transaction(static function (WpdbConnectionAdapter $connection) use (&$refused): void {
                try {
                    $connection->transaction(static function (): never {
                        throw new RuntimeException('deadlock');
                    });
                } catch (WordPressDatabaseException) {
                    // The savepoint is gone: the server ended the transaction.
                }

                $writes = [
                    'execute' => static fn (): int => $connection->execute('UPDATE wp_t SET a = 1'),
                    'insert' => static fn (): int => $connection->insert('wp_t', ['a' => 1]),
                    'update' => static fn () => $connection->update('wp_t', ['id' => 1, 'a' => 2]),
                    'delete' => static fn () => $connection->delete('wp_t', ['id' => 1]),
                ];
                foreach ($writes as $name => $write) {
                    try {
                        $write();
                    } catch (WordPressDatabaseException $wordPressDatabaseException) {
                        $refused[$name] = $wordPressDatabaseException->getMessage();
                    }
                }
            });
            self::fail('The outer boundary committed a transaction the server ended.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('work before and after that point may be committed', $wordPressDatabaseException->getMessage());
        }

        self::assertSame(['execute', 'insert', 'update', 'delete'], array_keys($refused));
        foreach ($refused as $message) {
            self::assertStringContainsString('ended by the server', $message);
        }

        // The failed ROLLBACK TO escalates to a full ROLLBACK at once; the
        // outermost boundary rolls back again when it ends.
        self::assertSame(['query', 'query', 'query', 'query', 'query', 'query'], array_column($wpdb->calls, 'method'));
        self::assertSame(['START TRANSACTION', 'SAVEPOINT wp_adapter_sp_0', 'SAVEPOINT wp_adapter_sp_1', 'ROLLBACK TO SAVEPOINT wp_adapter_sp_1', 'ROLLBACK', 'ROLLBACK'], $wpdb->sent);
    }
}
