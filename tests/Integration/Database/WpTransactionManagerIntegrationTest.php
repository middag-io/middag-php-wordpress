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
use Middag\WordPress\Database\WpTransactionManager;
use Middag\WordPress\Exception\WordPressDatabaseException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use wpdb;

/**
 * WP-006 row 21 on a real database: a failed boundary leaves no row of its
 * own, a nested failure rolls back only its savepoint.
 *
 * @internal
 */
#[CoversClass(WpTransactionManager::class)]
final class WpTransactionManagerIntegrationTest extends TestCase
{
    private wpdb $wpdb;

    private WpdbConnectionAdapter $connection;

    protected function setUp(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertInstanceOf(wpdb::class, $wpdb);
        $this->wpdb = $wpdb;
        $this->connection = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'acme_tx_'));
        $this->wpdb->query("CREATE TABLE IF NOT EXISTS {$this->table()} (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, label VARCHAR(20) NOT NULL) ENGINE=InnoDB");
        $this->wpdb->query("DELETE FROM {$this->table()}");
    }

    protected function tearDown(): void
    {
        $this->wpdb->query("DROP TABLE IF EXISTS {$this->table()}");
    }

    #[Test]
    public function aFailedBoundaryLeavesNoRowAndANestedOneOnlyItsOwn(): void
    {
        $manager = new WpTransactionManager($this->connection);
        $failure = new RuntimeException('stop');

        $returned = $manager->executeGraceful(function () use ($failure): never {
            $this->connection->insert('items', ['label' => 'graceful']);

            throw $failure;
        });
        self::assertSame($failure, $returned);

        try {
            $manager->executeAtomic(function () use ($failure): never {
                $this->connection->insert('items', ['label' => 'atomic']);

                throw $failure;
            });
            self::fail('The atomic failure was not rethrown.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        self::assertSame([], $this->labels());

        $manager->executeAtomic(function () use ($manager, $failure): void {
            $this->connection->insert('items', ['label' => 'outer']);

            try {
                $manager->executeGraceful(function () use ($failure): never {
                    $this->connection->insert('items', ['label' => 'nested']);

                    throw $failure;
                });
                self::fail('The nested graceful boundary returned the failure.');
            } catch (RuntimeException $runtimeException) {
                // The nested graceful boundary rethrows; the outer one goes on.
                self::assertSame($failure, $runtimeException);
            }
        });

        self::assertSame(['outer'], $this->labels());
    }

    #[Test]
    public function anInnerFailureIsUndoneAloneAndTheOuterBoundaryDecides(): void
    {
        $manager = new WpTransactionManager($this->connection);

        $manager->executeAtomic(function () use ($manager): void {
            $this->connection->insert('items', ['label' => 'row 1']);

            try {
                $manager->executeAtomic(function (): never {
                    $this->connection->insert('items', ['label' => 'row 2']);

                    throw new RuntimeException('inner');
                });
            } catch (RuntimeException) {
                // The outer boundary is not doomed: it goes on and commits.
            }

            self::assertSame(1, $this->rowCount(), 'The inner rollback undid more than its own work.');
        });

        self::assertSame(0, $this->connection->transactionDepth());
        self::assertSame(1, $this->rowCount());
        self::assertSame(['row 1'], $this->labels());
    }

    #[Test]
    public function anOuterFailureAfterASuccessfulInnerRollsBackBoth(): void
    {
        $manager = new WpTransactionManager($this->connection);
        $failure = new RuntimeException('outer');

        $returned = $manager->executeGraceful(function () use ($manager, $failure): never {
            $this->connection->insert('items', ['label' => 'row 1']);
            $manager->executeAtomic(fn (): int => $this->connection->insert('items', ['label' => 'row 2']));

            throw $failure;
        });

        self::assertSame($failure, $returned);
        self::assertSame(0, $this->rowCount());
    }

    #[Test]
    public function ddlThroughTheAdapterIsRefusedInsideABoundary(): void
    {
        $manager = new WpTransactionManager($this->connection);
        $ddl = $this->wpdb->prefix . 'acme_tx_ddl';
        $refused = null;

        try {
            $manager->executeAtomic(function () use ($manager, $ddl, &$refused): void {
                $this->connection->insert('items', ['label' => 'outer']);

                try {
                    $manager->executeAtomic(function () use ($ddl): never {
                        $this->connection->insert('items', ['label' => 'nested']);
                        $this->connection->execute("CREATE TABLE {$ddl} (id INT)");

                        throw new RuntimeException('not reached');
                    });
                } catch (WordPressDatabaseException $wordPressDatabaseException) {
                    $refused = $wordPressDatabaseException;
                }

                self::assertSame(0, $this->countOnASecondConnection(), 'Work was committed before the outer boundary ended.');
            });
        } finally {
            $this->wpdb->query("DROP TABLE IF EXISTS {$ddl}");
        }

        self::assertInstanceOf(WordPressDatabaseException::class, $refused);
        self::assertStringContainsString('DDL', $refused->getMessage());
        // The refusal rolled back the nested savepoint alone; the outer
        // boundary committed its own row.
        self::assertSame(['outer'], $this->labels());
    }

    #[Test]
    public function aTransactionEndedByTheServerIsNeverReportedAsCommitted(): void
    {
        // DDL sent past the adapter, straight through $wpdb, commits the
        // transaction implicitly, as a deadlock rolls it back: the savepoint
        // is gone, so the nested rollback fails and the outer boundary cannot
        // catch that failure and report a commit. The work before the DDL was
        // committed by it, and the write after it ran in autocommit before the
        // adapter could know: both rows stay, as the message warns.
        $manager = new WpTransactionManager($this->connection);
        $ddl = $this->wpdb->prefix . 'acme_tx_ddl';
        $inner = null;
        $shown = $this->wpdb->suppress_errors();

        try {
            $manager->executeAtomic(function () use ($manager, $ddl, &$inner): void {
                $this->connection->insert('items', ['label' => 'outer']);

                try {
                    $manager->executeAtomic(function () use ($ddl): never {
                        $this->wpdb->query("CREATE TABLE {$ddl} (id INT)");
                        $this->connection->insert('items', ['label' => 'nested']);

                        throw new RuntimeException('nested');
                    });
                } catch (Throwable $throwable) {
                    $inner = $throwable;
                }

                try {
                    $this->connection->insert('items', ['label' => 'refused']);
                    self::fail('A write ran after the server ended the transaction.');
                } catch (WordPressDatabaseException) {
                    // It would run in autocommit.
                }
            });
            self::fail('The outer boundary reported a commit the server never made.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('ended by the server', $wordPressDatabaseException->getMessage());
            self::assertStringContainsString('may be committed', $wordPressDatabaseException->getMessage());
        } finally {
            $this->wpdb->query("DROP TABLE IF EXISTS {$ddl}");
            $this->wpdb->suppress_errors($shown);
        }

        self::assertInstanceOf(WordPressDatabaseException::class, $inner);
        self::assertSame('nested', $inner->getPrevious()?->getMessage());
        self::assertSame(0, $this->connection->transactionDepth());
        self::assertSame(['outer', 'nested'], $this->labels());
    }

    #[Test]
    public function aSessionTheServerDroppedIsNeverReportedAsCommitted(): void
    {
        // wpdb reconnects on its own after the server dropped the session and
        // runs the statement again on the new one, in autocommit.
        $manager = new WpTransactionManager($this->connection);
        $shown = $this->wpdb->suppress_errors();

        try {
            $manager->executeAtomic(function (): void {
                $this->connection->insert('items', ['label' => 'before']);
                $this->killThisSession();
                $this->connection->insert('items', ['label' => 'after']);
            });
            self::fail('A transaction whose session the server dropped was reported as committed.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('ended by the server', $wordPressDatabaseException->getMessage());
        } finally {
            $this->wpdb->suppress_errors($shown);
        }

        // The server rolled back the work before the drop; the write after it
        // ran on the new session, in autocommit, as the message warns.
        self::assertSame(['after'], $this->labels());
        self::assertSame(0, $this->connection->transactionDepth());
    }

    #[Test]
    public function aRollbackDoesNotUndoAWriteToATableWithoutTransactions(): void
    {
        // The documented limit: MyISAM has no transactions, so its write
        // stays after the rollback, at depth 0 and in a savepoint alike.
        $legacy = $this->wpdb->prefix . 'acme_tx_legacy';
        $this->wpdb->query("CREATE TABLE {$legacy} (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, label VARCHAR(20) NOT NULL) ENGINE=MyISAM");

        try {
            $manager = new WpTransactionManager($this->connection);
            $returned = $manager->executeGraceful(function () use ($manager): never {
                $this->connection->insert('items', ['label' => 'innodb']);
                $this->connection->insert('legacy', ['label' => 'outer']);

                try {
                    $manager->executeAtomic(function (): never {
                        $this->connection->insert('legacy', ['label' => 'nested']);

                        throw new RuntimeException('nested');
                    });
                } catch (RuntimeException) {
                    // Rolled back to its savepoint, the MyISAM row stays.
                }

                throw new RuntimeException('outer');
            });

            self::assertInstanceOf(RuntimeException::class, $returned);
            self::assertSame(0, $this->rowCount());
            self::assertSame(['outer', 'nested'], array_map('strval', $this->wpdb->get_col("SELECT label FROM {$legacy} ORDER BY id")));
        } finally {
            $this->wpdb->query("DROP TABLE IF EXISTS {$legacy}");
        }
    }

    /**
     * Ends the session of `$wpdb` from a second connection, as a restart,
     * a failover or a `wait_timeout` would.
     */
    private function killThisSession(): void
    {
        $id = (int) $this->wpdb->get_var('SELECT CONNECTION_ID()');
        $second = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);

        try {
            self::assertNotFalse($second->query('KILL ' . $id));
        } finally {
            $second->close();
        }
    }

    /**
     * The committed rows, read on a connection of its own.
     */
    private function countOnASecondConnection(): int
    {
        $second = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);

        try {
            return (int) $second->get_var("SELECT COUNT(*) FROM {$this->table()}");
        } finally {
            $second->close();
        }
    }

    private function rowCount(): int
    {
        return (int) $this->wpdb->get_var("SELECT COUNT(*) FROM {$this->table()}");
    }

    private function table(): string
    {
        return $this->wpdb->prefix . 'acme_tx_items';
    }

    /**
     * @return list<string>
     */
    private function labels(): array
    {
        return array_map('strval', $this->wpdb->get_col("SELECT label FROM {$this->table()} ORDER BY id"));
    }
}
