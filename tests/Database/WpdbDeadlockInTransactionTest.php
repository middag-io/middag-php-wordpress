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
use wpdb;

/**
 * A deadlock (1213) rolls back the whole transaction on the server, and so
 * does a lock wait timeout (1205) when `innodb_rollback_on_timeout` is ON;
 * with InnoDB's default (OFF) the timeout rolls back only the statement.
 * When the work catches such a failure, the outer boundary must still not
 * report a commit.
 *
 * @internal
 */
final class WpdbDeadlockInTransactionTest extends TestCase
{
    private const string DEADLOCK = 'Deadlock found when trying to get lock; try restarting transaction';

    private const string LOCK_TABLE_FULL = 'The total number of locks exceeds the lock table size';

    private const string RECORD_CHANGED = "Record has changed since last read in table 'wp_t'";

    private const string TIMEOUT = 'Lock wait timeout exceeded; try restarting transaction';

    #[Test]
    #[DataProvider('writes')]
    public function aDeadlockTheWorkCaughtEndsTheTransaction(string $method): void
    {
        $wpdb = $this->failing(self::DEADLOCK, null);
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        try {
            $adapter->transaction(function (WpdbConnectionAdapter $connection) use ($method): void {
                try {
                    $this->call($connection, $method);
                    self::fail('The deadlock was not reported.');
                } catch (WordPressDatabaseException $wordPressDatabaseException) {
                    self::assertStringContainsString('Deadlock', (string) $wordPressDatabaseException->getPrevious()?->getMessage());
                }
            });
            self::fail('The outer boundary committed a transaction a deadlock rolled back.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('ended by the server', $wordPressDatabaseException->getMessage());
        }

        self::assertNotContains('COMMIT', $wpdb->sent);
        self::assertSame('ROLLBACK', $wpdb->sent[array_key_last($wpdb->sent)]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function writes(): iterable
    {
        yield 'execute' => ['execute'];

        yield 'insert' => ['insert'];

        yield 'update' => ['update'];

        yield 'delete' => ['delete'];

        yield 'fetch' => ['fetch'];

        yield 'fetchAll' => ['fetchAll'];
    }

    #[Test]
    public function aFullLockTableTheWorkCaughtEndsTheTransaction(): void
    {
        // InnoDB rolls back the whole transaction when the lock table is
        // full (1206), as it does on a deadlock.
        $wpdb = $this->failing(self::LOCK_TABLE_FULL, null);
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        try {
            $adapter->transaction(function (WpdbConnectionAdapter $connection): void {
                try {
                    $this->call($connection, 'execute');
                } catch (WordPressDatabaseException) {
                    // Caught by the work, which goes on.
                }
            });
            self::fail('The outer boundary committed a transaction a full lock table rolled back.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('ended by the server', $wordPressDatabaseException->getMessage());
        }

        self::assertNotContains('COMMIT', $wpdb->sent);
    }

    #[Test]
    public function aRecordChangedSinceLastReadTheWorkCaughtEndsTheTransaction(): void
    {
        // MariaDB with innodb_snapshot_isolation (ON by default from 11.8)
        // answers 1020 and rolls back the whole transaction.
        $wpdb = $this->failing(self::RECORD_CHANGED, null);
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        try {
            $adapter->transaction(function (WpdbConnectionAdapter $connection): void {
                try {
                    $this->call($connection, 'update');
                } catch (WordPressDatabaseException) {
                    // Caught by the work, which goes on.
                }

                $connection->execute('UPDATE wp_other SET a = 1');
            });
            self::fail('A write ran after the server rolled the transaction back on 1020.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('ended by the server', $wordPressDatabaseException->getMessage());
        }

        self::assertNotContains('UPDATE wp_other SET a = 1', $wpdb->sent);
        self::assertNotContains('COMMIT', $wpdb->sent);
    }

    #[Test]
    public function aLockWaitTimeoutThatTheWorkCatchesEndsTheBoundaryOfThePlugin(): void
    {
        $wpdb = $this->failing(self::TIMEOUT, '0');
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        try {
            $adapter->transaction(function (WpdbConnectionAdapter $connection): void {
                try {
                    $this->call($connection, 'execute');
                } catch (WordPressDatabaseException) {
                    // The server kept the transaction, and the work goes on.
                }
            });
            self::fail('A statement failed, so nothing is saved.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('Lock wait timeout', (string) $wordPressDatabaseException->getPrevious()?->getMessage());
            self::assertStringNotContainsString('ended by the server', $wordPressDatabaseException->getMessage());
        }

        self::assertSame('ROLLBACK', $wpdb->sent[array_key_last($wpdb->sent)]);
    }

    #[Test]
    public function aLockWaitTimeoutEndsTheTransactionWhenTheServerRollsItBack(): void
    {
        $wpdb = $this->failing(self::TIMEOUT, '1');
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        try {
            $adapter->transaction(function (WpdbConnectionAdapter $connection): void {
                try {
                    $this->call($connection, 'execute');
                } catch (WordPressDatabaseException) {
                    // Caught by the work, which goes on.
                }
            });
            self::fail('The outer boundary committed a transaction a lock wait timeout rolled back.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('ended by the server', $wordPressDatabaseException->getMessage());
        }

        self::assertNotContains('COMMIT', $wpdb->sent);
    }

    #[Test]
    public function theTimeoutSettingIsReadOncePerConnection(): void
    {
        $wpdb = $this->failing(self::TIMEOUT, '0');
        $first = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));
        $second = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'other_'));

        foreach ([$first, $second, $first] as $adapter) {
            try {
                $adapter->transaction(function (WpdbConnectionAdapter $connection): void {
                    $this->call($connection, 'execute');
                });
                self::fail('The statement times out.');
            } catch (WordPressDatabaseException) {
                // Each one asks if the server rolled the transaction back.
            }
        }

        self::assertSame(1, $wpdb->settingReads);
    }

    #[Test]
    public function aDeadlockOutsideABoundaryOnlyThrows(): void
    {
        $wpdb = $this->failing(self::DEADLOCK, null);
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        try {
            $this->call($adapter, 'execute');
        } catch (WordPressDatabaseException) {
        }

        $adapter->transaction(static fn (): null => null);

        self::assertSame('COMMIT', $wpdb->sent[array_key_last($wpdb->sent)]);
    }

    private function call(WpdbConnectionAdapter $connection, string $method): void
    {
        match ($method) {
            'execute' => $connection->execute('UPDATE wp_t SET a = 1 WHERE id = 1'),
            'insert' => $connection->insert('wp_t', ['a' => 1]),
            'update' => $connection->update('wp_t', ['id' => 1, 'a' => 1]),
            'delete' => $connection->delete('wp_t', ['id' => 1]),
            'fetch' => $connection->fetch('SELECT * FROM wp_t WHERE id = 1 FOR UPDATE'),
            'fetchAll' => $connection->fetchAll('SELECT * FROM wp_t FOR UPDATE'),
            default => self::fail('Unknown method ' . $method),
        };
    }

    /**
     * A wpdb whose every statement on `wp_t` fails with `$error`, as wpdb
     * reports it in `last_error`, and whose `innodb_rollback_on_timeout` is
     * `$rollbackOnTimeout`.
     */
    private function failing(string $error, ?string $rollbackOnTimeout): object
    {
        return new class($error, $rollbackOnTimeout) extends wpdb {
            public int $settingReads = 0;

            public function __construct(private readonly string $error, private readonly ?string $rollbackOnTimeout) {}

            public function query(string $query): bool|int
            {
                if ($this->answers($query, $answer)) {
                    return $answer;
                }

                parent::query($query);

                return $this->fails($query) ? false : 1;
            }

            public function insert(string $table, array $data, mixed $format = null): false|int
            {
                parent::insert($table, $data, $format);

                return $this->fails($table) ? false : 1;
            }

            public function update(string $table, array $data, array $where, mixed $format = null, mixed $where_format = null): false|int
            {
                parent::update($table, $data, $where, $format, $where_format);

                return $this->fails($table) ? false : 1;
            }

            public function delete(string $table, array $where, mixed $where_format = null): false|int
            {
                parent::delete($table, $where, $where_format);

                return $this->fails($table) ? false : 1;
            }

            public function get_row(?string $query = null, string $output = 'OBJECT', int $y = 0): mixed
            {
                parent::get_row($query, $output, $y);
                $this->fails((string) $query);

                return null;
            }

            public function get_results(?string $query = null, string $output = 'OBJECT'): ?array
            {
                parent::get_results($query, $output);
                $this->fails((string) $query);

                return null;
            }

            public function get_var(?string $query = null, int $x = 0, int $y = 0): ?string
            {
                if ($query === 'SELECT @@innodb_rollback_on_timeout') {
                    ++$this->settingReads;
                    $this->last_error = '';

                    return $this->rollbackOnTimeout;
                }

                return parent::get_var($query, $x, $y);
            }

            private function fails(string $sql): bool
            {
                $this->last_error = str_contains($sql, 'wp_t') ? $this->error : '';

                return $this->last_error !== '';
            }
        };
    }
}
