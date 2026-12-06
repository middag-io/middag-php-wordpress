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

use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Exception\WordPressDatabaseException;
use PHPUnit\Framework\Attributes\CoversClass;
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
#[CoversClass(WpdbConnectionAdapter::class)]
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

        self::assertSame(['START TRANSACTION', 'SAVEPOINT wp_adapter_sp_0', 'ROLLBACK'], $wpdb->sent);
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

        self::assertSame(['query', 'query', 'query', 'query', 'query'], array_column($wpdb->calls, 'method'));
        self::assertSame(['START TRANSACTION', 'SAVEPOINT wp_adapter_sp_0', 'SAVEPOINT wp_adapter_sp_1', 'ROLLBACK TO SAVEPOINT wp_adapter_sp_1', 'ROLLBACK'], $wpdb->sent);
    }
}
