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
use stdClass;
use wpdb;

/**
 * A read/write-splitting drop-in (HyperDB, LudicrousDB) points `$wpdb->dbh`
 * at a replica for a read inside a boundary, while the primary still holds
 * the open transaction. The session check then fails before the adapter's
 * own rollback statement: the failed boundary must still send a `ROLLBACK`,
 * which the drop-in routes to the primary as a write, so the primary's
 * transaction never stays open for the next `START TRANSACTION` to commit.
 *
 * @internal
 */
final class WpdbSplitDropInRollbackTest extends TestCase
{
    #[Test]
    public function aFailedOutermostBoundaryRollsBackThePrimaryAfterAReplicaRead(): void
    {
        $wpdb = $this->split();
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        try {
            $adapter->transaction(static function (WpdbConnectionAdapter $connection): never {
                $connection->execute('INSERT INTO wp_t (a) VALUES (1)');
                $connection->fetch('SELECT a FROM wp_o');

                throw new RuntimeException('validation');
            });
            self::fail('The failed boundary did not throw.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('session changed', $wordPressDatabaseException->getMessage());
            self::assertInstanceOf(RuntimeException::class, $wordPressDatabaseException->getPrevious());
        }

        self::assertSame(0, $adapter->transactionDepth());
        self::assertSame(['primary', 'ROLLBACK'], $wpdb->last());
        self::assertTrue($wpdb->rolledBackPrimary());
    }

    #[Test]
    public function aWriteRefusedAfterAReplicaReadRollsBackThePrimary(): void
    {
        $wpdb = $this->split();
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        try {
            $adapter->transaction(static function (WpdbConnectionAdapter $connection): void {
                $connection->execute('INSERT INTO wp_t (a) VALUES (1)');
                $connection->fetch('SELECT a FROM wp_o');
                $connection->execute('INSERT INTO wp_t (a) VALUES (2)');
            });
            self::fail('A write after a replica read was not refused.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('session changed', $wordPressDatabaseException->getMessage());
        }

        self::assertNotContains('INSERT INTO wp_t (a) VALUES (2)', $wpdb->statements());
        self::assertNotContains('COMMIT', $wpdb->statements());
        self::assertSame(['primary', 'ROLLBACK'], $wpdb->last());
        self::assertTrue($wpdb->rolledBackPrimary());
    }

    #[Test]
    public function aFailedNestedBoundaryRollsBackTheWholeTransactionOnThePrimary(): void
    {
        $wpdb = $this->split();
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));
        $afterNested = [];

        try {
            $adapter->transaction(static function (WpdbConnectionAdapter $connection) use ($wpdb, &$afterNested): void {
                try {
                    $connection->transaction(static function (WpdbConnectionAdapter $nested): never {
                        $nested->execute('INSERT INTO wp_t (a) VALUES (1)');
                        $nested->fetch('SELECT a FROM wp_o');

                        throw new RuntimeException('validation');
                    });
                    self::fail('The failed nested boundary did not throw.');
                } catch (WordPressDatabaseException) {
                    // Caught by the outer work, which goes on.
                }

                $afterNested = $wpdb->statements();
            });
            self::fail('The outer boundary committed after its nested boundary lost the session.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('ended by the server', $wordPressDatabaseException->getMessage());
        }

        // The savepoint is not rolled back on the replica: the whole
        // transaction is rolled back on the primary when the nested frame fails.
        self::assertNotContains('ROLLBACK TO SAVEPOINT wp_adapter_sp_1', $wpdb->statements());
        self::assertSame('ROLLBACK', $afterNested[array_key_last($afterNested)] ?? null);
        self::assertNotContains('COMMIT', $wpdb->statements());
        self::assertTrue($wpdb->rolledBackPrimary());
        self::assertSame(0, $adapter->transactionDepth());
    }

    #[Test]
    public function aSessionTheDropInCannotNameRollsBackThePrimary(): void
    {
        // A drop-in whose replica answers no SELECT CONNECTION_ID(): the
        // session is not known, which the check reads as changed.
        $wpdb = $this->split(replicaId: null);
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        try {
            $adapter->transaction(static function (WpdbConnectionAdapter $connection): never {
                $connection->execute('INSERT INTO wp_t (a) VALUES (1)');
                $connection->fetchAll('SELECT a FROM wp_o');

                throw new RuntimeException('validation');
            });
            self::fail('The failed boundary did not throw.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('session changed', $wordPressDatabaseException->getMessage());
        }

        self::assertSame(['primary', 'ROLLBACK'], $wpdb->last());
        self::assertTrue($wpdb->rolledBackPrimary());
    }

    #[Test]
    public function theNextBoundaryStartsAfterTheRollbackOnThePrimary(): void
    {
        $wpdb = $this->split();
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        try {
            $adapter->transaction(static function (WpdbConnectionAdapter $connection): never {
                $connection->execute('INSERT INTO wp_t (a) VALUES (1)');
                $connection->fetch('SELECT a FROM wp_o');

                throw new RuntimeException('validation');
            });
        } catch (WordPressDatabaseException) {
            // Expected.
        }

        $adapter->transaction(static fn (): null => null);

        $primary = $wpdb->onPrimary();
        $insert = array_search('INSERT INTO wp_t (a) VALUES (1)', $primary, true);
        $start = array_search('START TRANSACTION', array_slice($primary, (int) $insert, null, true), true);
        self::assertIsInt($insert);
        self::assertIsInt($start);
        self::assertContains('ROLLBACK', array_slice($primary, $insert, $start - $insert));
    }

    #[Test]
    public function aRollbackThatFailedIsNotSentAgain(): void
    {
        $wpdb = new class extends wpdb {
            public function query(string $query): bool|int
            {
                if ($this->answers($query, $answer)) {
                    return $answer;
                }

                parent::query($query);
                $this->last_error = $query === 'ROLLBACK' ? 'Lost connection to server during query' : '';

                return $this->last_error === '' ? 1 : false;
            }
        };
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        try {
            $adapter->transaction(static function (): never {
                throw new RuntimeException('validation');
            });
            self::fail('The failed boundary did not throw.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('ROLLBACK failed', $wordPressDatabaseException->getMessage());
        }

        self::assertSame(['START TRANSACTION', 'SAVEPOINT wp_adapter_sp_0', 'ROLLBACK TO SAVEPOINT wp_adapter_sp_0', 'ROLLBACK'], $wpdb->sent);
    }

    /**
     * @param list<string> $sent
     */
    #[Test]
    #[DataProvider('whoOpenedIt')]
    public function aSessionIdThatThrowsRollsBackTheNewTransaction(bool $ofOtherCode, array $sent): void
    {
        // A drop-in without mysqli that throws on SELECT CONNECTION_ID()
        // right after START TRANSACTION: the open transaction is rolled
        // back, so the next START TRANSACTION does not commit it.
        $wpdb = new class extends wpdb {
            protected object $dbh;

            public function __construct()
            {
                $this->dbh = new stdClass();
            }

            public function get_var(?string $query = null, int $x = 0, int $y = 0): ?string
            {
                if ($query === 'SELECT CONNECTION_ID()') {
                    throw new RuntimeException('no session id here');
                }

                return parent::get_var($query, $x, $y);
            }
        };
        $wpdb->open_elsewhere = $ofOtherCode;
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));
        $ran = false;

        try {
            $adapter->transaction(static function () use (&$ran): void {
                $ran = true;
            });
            self::fail('A boundary opened without a known session.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('could not be read', $wordPressDatabaseException->getMessage());
            self::assertInstanceOf(RuntimeException::class, $wordPressDatabaseException->getPrevious());
        }

        self::assertFalse($ran);
        self::assertSame($sent, $wpdb->sent);
        self::assertSame(0, $adapter->transactionDepth());
    }

    /** @return iterable<string, array{bool, list<string>}> */
    public static function whoOpenedIt(): iterable
    {
        yield 'the library' => [false, ['START TRANSACTION', 'ROLLBACK']];

        yield 'other code, whose transaction stays' => [true, ['SELECT @@autocommit']];
    }

    /**
     * A wpdb that routes like a read/write-splitting drop-in: a read
     * (`get_row()`, `get_results()`) points `$dbh` at the replica handle, any
     * other statement at the primary one. Neither handle is a mysqli one, so
     * the adapter asks `SELECT CONNECTION_ID()`, answered by the server the
     * handle points at.
     */
    private function split(?int $replicaId = 9): object
    {
        return new class($replicaId) extends wpdb {
            protected object $dbh;

            /** @var list<array{0: string, 1: string}> each statement with the server that ran it */
            private array $routed = [];

            private readonly object $primary;

            private readonly object $replica;

            public function __construct(private readonly ?int $replicaId)
            {
                $this->primary = new stdClass();
                $this->replica = new stdClass();
                $this->dbh = $this->primary;
            }

            public function query(string $query): bool|int
            {
                if ($this->answers($query, $answer)) {
                    return $answer;
                }

                $this->dbh = $this->primary;
                $this->routed[] = ['primary', $query];

                return parent::query($query);
            }

            public function get_row(?string $query = null, string $output = 'OBJECT', int $y = 0): mixed
            {
                $this->dbh = $this->replica;
                $this->routed[] = ['replica', (string) $query];

                return parent::get_row($query, $output, $y);
            }

            public function get_results(?string $query = null, string $output = 'OBJECT'): ?array
            {
                $this->dbh = $this->replica;
                $this->routed[] = ['replica', (string) $query];

                return parent::get_results($query, $output);
            }

            public function get_var(?string $query = null, int $x = 0, int $y = 0): ?string
            {
                if ($query === 'SELECT CONNECTION_ID()') {
                    if ($this->dbh === $this->primary) {
                        return '7';
                    }

                    return $this->replicaId === null ? null : (string) $this->replicaId;
                }

                return parent::get_var($query, $x, $y);
            }

            /**
             * @return list<string> what was sent, the session checks left out
             */
            public function statements(): array
            {
                return array_values(array_filter($this->sent, static fn (string $sql): bool => $sql !== 'SELECT CONNECTION_ID()'));
            }

            /**
             * @return array{0: string, 1: string} the last statement and its server
             */
            public function last(): array
            {
                return $this->routed[array_key_last($this->routed)];
            }

            /**
             * @return list<string> the statements the primary ran
             */
            public function onPrimary(): array
            {
                return array_values(array_map(static fn (array $pair): string => $pair[1], array_filter($this->routed, static fn (array $pair): bool => $pair[0] === 'primary')));
            }

            public function rolledBackPrimary(): bool
            {
                return \in_array('ROLLBACK', $this->onPrimary(), true);
            }
        };
    }
}
