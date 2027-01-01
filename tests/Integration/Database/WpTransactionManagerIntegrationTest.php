<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Database;

use Closure;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Database\WpTransactionManager;
use Middag\WordPress\Exception\WordPressDatabaseException;
use mysqli;
use mysqli_result;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;
use wpdb;

/**
 * WP-006 row 21 on a real database: a failed boundary leaves no row of its
 * own, a nested failure rolls back only its savepoint.
 *
 * @internal
 */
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
    public function aFailedBoundaryLeavesNoRow(): void
    {
        $manager = new WpTransactionManager($this->connection, new NullLogger());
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
    }

    #[Test]
    public function anInnerFailureThatTheCodeCaughtLeavesNoRowOfTheWholeTransaction(): void
    {
        $manager = new WpTransactionManager($this->connection, new NullLogger());
        $failure = new RuntimeException('inner');

        $returned = $manager->executeGraceful(function () use ($manager, $failure): void {
            $this->connection->insert('items', ['label' => 'row 1']);

            try {
                $manager->executeAtomic(function () use ($failure): never {
                    $this->connection->insert('items', ['label' => 'row 2']);

                    throw $failure;
                });
            } catch (RuntimeException) {
                // The code goes on, and nothing of it is saved.
            }

            $this->connection->insert('items', ['label' => 'row 3']);
        });

        self::assertSame($failure, $returned);
        self::assertSame(0, $this->connection->transactionDepth());
        self::assertSame([], $this->labels());
    }

    #[Test]
    #[DataProvider('refusedStatements')]
    public function aStatementThatTheDatabaseRefusedEndsTheTransactionWhenTheCodeCatchesIt(string $column): void
    {
        $manager = new WpTransactionManager($this->connection, new NullLogger());
        $caught = null;
        $suppressed = $GLOBALS['wpdb']->suppress_errors(true);

        try {
            $returned = $manager->executeGraceful(function () use ($column, &$caught): string {
                $id = $this->connection->insert('items', ['label' => 'row 1']);

                try {
                    $this->connection->insert('items', [$column => $id]);
                } catch (MiddagPersistenceException $exception) {
                    $caught = $exception;
                }

                $this->connection->insert('items', ['label' => 'row 2']);

                return 'done';
            });
        } finally {
            $GLOBALS['wpdb']->suppress_errors($suppressed);
        }

        self::assertInstanceOf(MiddagPersistenceException::class, $caught);
        self::assertSame($caught, $returned, 'the first failure is the answer');
        self::assertSame([], $this->labels());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedStatements(): iterable
    {
        yield 'a repeated key' => ['id'];

        yield 'a column that does not exist' => ['nope'];
    }

    #[Test]
    public function whatTheOuterCodeThrowsByItselfReachesTheCaller(): void
    {
        $manager = new WpTransactionManager($this->connection, new NullLogger());
        $own = new RuntimeException('The order was refused.');

        $returned = $manager->executeGraceful(function () use ($manager, $own): never {
            $this->connection->insert('items', ['label' => 'row 1']);

            try {
                $manager->executeAtomic(static fn (): never => throw new RuntimeException('inner'));
            } catch (RuntimeException) {
                throw $own;
            }
        });

        self::assertSame($own, $returned);
        self::assertSame([], $this->labels());
    }

    #[Test]
    public function anOuterFailureAfterASuccessfulInnerRollsBackBoth(): void
    {
        $manager = new WpTransactionManager($this->connection, new NullLogger());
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
        $manager = new WpTransactionManager($this->connection, new NullLogger());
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
            self::fail('The refusal did not end the outer boundary.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            // The outer boundary answers with the refusal, its first failure.
            self::assertSame($refused, $wordPressDatabaseException);
            self::assertStringContainsString('DDL', $wordPressDatabaseException->getMessage());
        } finally {
            $this->wpdb->query("DROP TABLE IF EXISTS {$ddl}");
        }

        // The server never saw the statement, so nothing was committed.
        self::assertSame([], $this->labels());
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
        $manager = new WpTransactionManager($this->connection, new NullLogger());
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
        self::assertSame('nested', $inner->getPrevious()?->getPrevious()?->getMessage());
        self::assertSame(0, $this->connection->transactionDepth());
        self::assertSame(['outer', 'nested'], $this->labels());
    }

    #[Test]
    public function aSessionTheServerDroppedIsNeverReportedAsCommitted(): void
    {
        // wpdb reconnects on its own after the server dropped the session and
        // runs the statement again on the new one, in autocommit.
        $manager = new WpTransactionManager($this->connection, new NullLogger());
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
    public function aRecordChangedSinceLastReadTheWorkCaughtIsNeverReportedAsCommitted(): void
    {
        // MariaDB with innodb_snapshot_isolation ON (the default from 11.8)
        // answers 1020 to a write on a row another session changed after
        // this transaction's snapshot, and rolls the whole transaction back.
        $isolation = $this->wpdb->get_var('SELECT @@innodb_snapshot_isolation');
        $this->wpdb->last_error = '';

        if (!\in_array($isolation, ['1', 'ON'], true)) {
            self::markTestSkipped('The server has no innodb_snapshot_isolation, or it is OFF.');
        }

        $table = $this->table();
        $this->wpdb->query("INSERT INTO {$table} (id, label) VALUES (1, 'one')");
        $other = $this->secondConnection();
        $manager = new WpTransactionManager($this->connection, new NullLogger());
        $changed = null;
        $shown = $this->wpdb->suppress_errors();

        try {
            $manager->executeAtomic(function () use ($other, $table, &$changed): void {
                $this->connection->fetch("SELECT label FROM {$table} WHERE id = 1");
                self::assertTrue($other->query("UPDATE {$table} SET label = 'other' WHERE id = 1"));

                try {
                    $this->connection->execute("UPDATE {$table} SET label = 'this' WHERE id = 1");
                } catch (WordPressDatabaseException $wordPressDatabaseException) {
                    $changed = $wordPressDatabaseException;
                }

                try {
                    $this->connection->insert('items', ['label' => 'after']);
                    self::fail('A write ran after 1020 rolled the transaction back.');
                } catch (WordPressDatabaseException) {
                    // It would run in autocommit.
                }
            });
            self::fail('The outer boundary reported a commit after 1020.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('ended by the server', $wordPressDatabaseException->getMessage());
        } finally {
            $this->wpdb->suppress_errors($shown);
            $other->close();
        }

        self::assertInstanceOf(WordPressDatabaseException::class, $changed);
        self::assertStringContainsString('Record has changed since last read', $changed->getMessage());
        self::assertSame(['other'], $this->labels());
    }

    #[Test]
    public function aDeadlockTheWorkCaughtIsNeverReportedAsCommitted(): void
    {
        // The deadlock victim's whole transaction is rolled back by the
        // server; a write after the work caught it would run in autocommit.
        $table = $this->table();
        $this->wpdb->query("INSERT INTO {$table} (id, label) VALUES (1, 'one'), (2, 'two')");
        $other = $this->secondConnection();
        $manager = new WpTransactionManager($this->connection, new NullLogger());
        $deadlock = null;
        $shown = $this->wpdb->suppress_errors();

        try {
            // The other transaction holds row 2 and is the heavier one, so
            // the server picks this one as the victim.
            self::assertTrue($other->query('START TRANSACTION'));
            self::assertTrue($other->query("INSERT INTO {$table} (label) VALUES " . implode(', ', array_fill(0, 50, "('other')"))));
            self::assertTrue($other->query("UPDATE {$table} SET label = 'other 2' WHERE id = 2"));

            $manager->executeAtomic(function () use ($other, $table, &$deadlock): void {
                $this->connection->execute("UPDATE {$table} SET label = 'this 1' WHERE id = 1");
                $other->query("UPDATE {$table} SET label = 'other 1' WHERE id = 1", MYSQLI_ASYNC);
                $this->awaitALockWait();

                try {
                    $this->connection->execute("UPDATE {$table} SET label = 'this 2' WHERE id = 2");
                } catch (WordPressDatabaseException $wordPressDatabaseException) {
                    $deadlock = $wordPressDatabaseException;
                }

                try {
                    $this->connection->insert('items', ['label' => 'after']);
                    self::fail('A write ran after the deadlock rolled the transaction back.');
                } catch (WordPressDatabaseException) {
                    // It would run in autocommit.
                }
            });
            self::fail('The outer boundary reported a commit after a deadlock.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('ended by the server', $wordPressDatabaseException->getMessage());
        } finally {
            $this->wpdb->suppress_errors($shown);
            $other->reap_async_query();
            $other->query('ROLLBACK');
            $other->close();
        }

        self::assertInstanceOf(WordPressDatabaseException::class, $deadlock);
        self::assertStringContainsString('Deadlock', (string) $deadlock->getPrevious()?->getMessage());
        self::assertSame(['one', 'two'], $this->labels());
    }

    #[Test]
    public function aDeadlockSentStraightThroughWpdbWithNoNestedBoundaryIsNeverReportedAsCommitted(): void
    {
        // WordPress core writes through $wpdb inside a plugin's boundary and
        // swallows the error: the work returns, and no savepoint of a nested
        // boundary fails. The outermost boundary's own savepoint is gone, so
        // its release fails and the boundary does not commit.
        $table = $this->table();
        $this->wpdb->query("INSERT INTO {$table} (id, label) VALUES (1, 'one'), (2, 'two')");
        $other = $this->secondConnection();
        $manager = new WpTransactionManager($this->connection, new NullLogger());
        $shown = $this->wpdb->suppress_errors();

        try {
            self::assertTrue($other->query('START TRANSACTION'));
            self::assertTrue($other->query("INSERT INTO {$table} (label) VALUES " . implode(', ', array_fill(0, 50, "('other')"))));
            self::assertTrue($other->query("UPDATE {$table} SET label = 'other 2' WHERE id = 2"));

            $manager->executeAtomic(function () use ($other, $table): void {
                $this->connection->execute("UPDATE {$table} SET label = 'this 1' WHERE id = 1");
                $other->query("UPDATE {$table} SET label = 'other 1' WHERE id = 1", MYSQLI_ASYNC);
                $this->awaitALockWait();
                self::assertFalse($this->wpdb->query("UPDATE {$table} SET label = 'this 2' WHERE id = 2"));
            });
            self::fail('The outer boundary reported a commit after a deadlock it did not see.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('ended by the server', $wordPressDatabaseException->getMessage());
        } finally {
            $this->wpdb->suppress_errors($shown);
            $other->reap_async_query();
            $other->query('ROLLBACK');
            $other->close();
        }

        self::assertSame(0, $this->connection->transactionDepth());
        self::assertSame(['one', 'two'], $this->labels());
    }

    #[Test]
    public function ddlSentStraightThroughWpdbWithNoNestedBoundaryIsNeverReportedAsCommitted(): void
    {
        // DDL commits the open work implicitly and ends the transaction; the
        // write after it runs in autocommit. Both stay, as the message warns,
        // but the boundary does not report a commit.
        $manager = new WpTransactionManager($this->connection, new NullLogger());
        $ddl = $this->wpdb->prefix . 'acme_tx_ddl';
        $shown = $this->wpdb->suppress_errors();

        try {
            $manager->executeAtomic(function () use ($ddl): void {
                $this->connection->insert('items', ['label' => 'before']);
                $this->wpdb->query("CREATE TABLE {$ddl} (id INT)");
                $this->connection->insert('items', ['label' => 'after']);
            });
            self::fail('The outer boundary reported a commit after DDL ended the transaction.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('ended by the server', $wordPressDatabaseException->getMessage());
            self::assertStringContainsString('may be committed', $wordPressDatabaseException->getMessage());
        } finally {
            $this->wpdb->query("DROP TABLE IF EXISTS {$ddl}");
            $this->wpdb->suppress_errors($shown);
        }

        self::assertSame(0, $this->connection->transactionDepth());
        self::assertSame(['before', 'after'], $this->labels());
    }

    /**
     * A statement sent past the library ended the transaction, and then the work
     * failed: who called has to know that part may be saved.
     *
     * @param list<string> $saved
     */
    #[Test]
    #[DataProvider('directStatements')]
    public function aFailureAfterADirectStatementSaysThatPartMayBeSaved(string $sql, array $saved): void
    {
        $manager = new WpTransactionManager($this->connection, new NullLogger());
        $shown = $this->wpdb->suppress_errors();

        try {
            $failure = $manager->executeGraceful(function () use ($sql): never {
                $this->connection->insert('items', ['label' => 'before']);
                $this->wpdb->query(sprintf($sql, $this->table()));

                throw new RuntimeException('the work');
            });
        } finally {
            $this->wpdb->suppress_errors($shown);
        }

        self::assertInstanceOf(WordPressDatabaseException::class, $failure);
        self::assertStringContainsString('part of the work may be saved', $failure->getMessage());
        self::assertSame(\count($saved), $this->countOnASecondConnection());
        self::assertSame($saved, $this->labels());
        self::assertSame(0, $this->connection->transactionDepth());

        // The connection is whole again.
        $manager->executeAtomic(fn (): int => $this->connection->insert('items', ['label' => 'next']));
        self::assertSame([...$saved, 'next'], $this->labels());
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function directStatements(): iterable
    {
        yield 'START TRANSACTION' => ['START TRANSACTION', ['before']];

        yield 'COMMIT' => ['COMMIT', ['before']];

        yield 'ROLLBACK' => ['ROLLBACK', []];

        yield 'ALTER TABLE' => ["ALTER TABLE %s COMMENT = 'x'", ['before']];
    }

    /**
     * The failure is in an inner boundary, which knows it, and the outer work
     * may answer in its own way: who called, or the log, still says it.
     */
    #[Test]
    #[DataProvider('answersOfTheOuterWork')]
    public function aFailureInsideAfterADirectStatementIsNeverSilent(Closure $answer, string $message, bool $isInTheLog): void
    {
        $manager = new WpTransactionManager($this->connection, new NullLogger());
        $other = new WpTransactionManager(new WpdbConnectionAdapter($this->wpdb, new WpTableNames($this->wpdb, 'other_')), new NullLogger());
        $shown = $this->wpdb->suppress_errors();
        $log = (string) tempnam(sys_get_temp_dir(), 'silent');
        $before = ini_set('error_log', $log);
        $inner = null;

        try {
            $failure = $manager->executeGraceful(function () use ($other, $answer, &$inner): void {
                $this->connection->insert('items', ['label' => 'before']);

                try {
                    $other->executeAtomic(function (): never {
                        $this->wpdb->query("ALTER TABLE {$this->table()} COMMENT = 'x'");

                        throw new RuntimeException('the inner work');
                    });
                } catch (Throwable $throwable) {
                    $inner = $throwable;
                    $answer($throwable);
                }
            });
        } finally {
            ini_set('error_log', (string) $before);
            $this->wpdb->suppress_errors($shown);
        }

        $logged = (string) file_get_contents($log);
        unlink($log);
        self::assertInstanceOf(WordPressDatabaseException::class, $inner);
        self::assertStringContainsString('part of the work may be saved', $inner->getMessage());
        self::assertInstanceOf(Throwable::class, $failure);
        self::assertStringContainsString($message, $failure->getMessage());
        self::assertSame($isInTheLog ? 1 : 0, substr_count($logged, 'Part of the work may be saved. Look before you do it again'), $logged);
        self::assertSame(['before'], $this->labels());
    }

    /** @return iterable<string, array{Closure(Throwable): void, string, bool}> */
    public static function answersOfTheOuterWork(): iterable
    {
        yield 'it lets the failure pass' => [static fn (Throwable $failure): never => throw $failure, 'part of the work may be saved', false];

        yield 'it throws its own' => [static fn (Throwable $failure): never => throw new RuntimeException('of the application', 0, $failure), 'of the application', true];

        yield 'it goes on' => [static fn (Throwable $failure): null => null, 'may be committed', false];
    }

    /** Nothing is saved there, so a line would send somebody to look for nothing. */
    #[Test]
    public function anOrdinaryRollbackWritesNothingInTheLog(): void
    {
        $manager = new WpTransactionManager($this->connection, new NullLogger());
        $log = (string) tempnam(sys_get_temp_dir(), 'ordinary');
        $before = ini_set('error_log', $log);

        try {
            foreach ([false, true] as $nested) {
                $work = function (): never {
                    $this->connection->insert('items', ['label' => 'undone']);

                    throw new RuntimeException('of the application');
                };
                $failure = $manager->executeGraceful($nested ? static fn (): mixed => $manager->executeAtomic($work) : $work);
                self::assertInstanceOf(RuntimeException::class, $failure);
            }
        } finally {
            ini_set('error_log', (string) $before);
        }

        $logged = (string) file_get_contents($log);
        unlink($log);
        self::assertSame('', $logged);
        self::assertSame([], $this->labels());
    }

    /**
     * The outer work goes on after the inner failure and writes again: the
     * refusal is of the library, so it says it, and the log does not.
     */
    #[Test]
    public function theRefusalOfAWriteAfterTheEndSaysThatPartMayBeSaved(): void
    {
        $manager = new WpTransactionManager($this->connection, new NullLogger());
        $other = new WpTransactionManager(new WpdbConnectionAdapter($this->wpdb, new WpTableNames($this->wpdb, 'other_')), new NullLogger());
        $shown = $this->wpdb->suppress_errors();
        $failures = [];

        try {
            foreach ([fn (): int => $this->connection->insert('items', ['label' => 'after']), static fn (): mixed => $manager->executeAtomic(static fn (): null => null)] as $next) {
                $failures[] = $manager->executeGraceful(function () use ($other, $next): void {
                    try {
                        $other->executeAtomic(function (): never {
                            $this->wpdb->query("ALTER TABLE {$this->table()} COMMENT = 'x'");

                            throw new RuntimeException('the inner work');
                        });
                    } catch (Throwable) {
                        // The outer work does not look at it.
                    }

                    $next();
                });
            }
        } finally {
            $this->wpdb->suppress_errors($shown);
        }

        foreach ($failures as $failure) {
            self::assertInstanceOf(WordPressDatabaseException::class, $failure);
            self::assertStringContainsString('was ended by the server, and part of the work may be saved', $failure->getMessage());
        }
    }

    #[Test]
    public function aStatementThatEndsTheTransactionIsRefusedThroughTheAdapterInsideABoundary(): void
    {
        // The refused ROLLBACK never reaches the server: the work before it
        // stays in the transaction and commits with the work after it.
        $manager = new WpTransactionManager($this->connection, new NullLogger());
        $refused = null;

        $manager->executeAtomic(function () use (&$refused): void {
            $this->connection->insert('items', ['label' => 'w1']);

            try {
                $this->connection->execute('ROLLBACK');
            } catch (WordPressDatabaseException $wordPressDatabaseException) {
                $refused = $wordPressDatabaseException;
            }

            $this->connection->insert('items', ['label' => 'w2']);
        });

        self::assertInstanceOf(WordPressDatabaseException::class, $refused);
        self::assertSame(['w1', 'w2'], $this->labels());
        self::assertSame(2, $this->countOnASecondConnection());
    }

    /**
     * @param string $sql a statement that would commit the open work
     */
    #[Test]
    #[DataProvider('commitsTheOpenWork')]
    public function aStatementThatWouldCommitTheOpenWorkIsRefusedSoAFailureLeavesNoRow(string $sql): void
    {
        // Sent, each would commit w1 before the boundary fails; refused, the
        // failure rolls w1 back. The procedure commits in its body. The
        // compound statement and EXECUTE IMMEDIATE commit on MariaDB; MySQL
        // has neither outside a routine and refuses them as a syntax error.
        // Both servers skip a comment gated on a later version and run the
        // COMMIT after it.
        $procedure = $this->wpdb->prefix . 'acme_tx_commit';
        $this->wpdb->query("DROP PROCEDURE IF EXISTS {$procedure}");
        $this->wpdb->query("CREATE PROCEDURE {$procedure}() COMMIT");

        $sql = str_replace('{procedure}', $procedure, str_replace('{items}', $this->table(), $sql));
        $refused = null;

        try {
            (new WpTransactionManager($this->connection, new NullLogger()))->executeAtomic(function () use ($sql, &$refused): never {
                $this->connection->insert('items', ['label' => 'w1']);

                try {
                    $this->connection->execute($sql);
                } catch (WordPressDatabaseException $wordPressDatabaseException) {
                    $refused = $wordPressDatabaseException;
                }

                throw new RuntimeException('after');
            });
        } catch (RuntimeException) {
            // Expected.
        } finally {
            $this->wpdb->query("DROP PROCEDURE IF EXISTS {$procedure}");
        }

        self::assertInstanceOf(WordPressDatabaseException::class, $refused);
        self::assertSame([], $this->labels());
        self::assertSame(0, $this->countOnASecondConnection());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function commitsTheOpenWork(): iterable
    {
        yield 'set autocommit in backticks' => ['SET `autocommit` = 1'];

        yield 'set @@autocommit in backticks' => ['SET @@`autocommit` = 1'];

        yield 'check table' => ['CHECK TABLE {items}'];

        yield 'call' => ['CALL {procedure}()'];

        yield 'a compound statement' => ['IF 1 THEN COMMIT; END IF'];

        yield 'execute immediate' => ["EXECUTE IMMEDIATE 'COMMIT'"];

        yield 'commit after a version-gated comment the server skips' => ['/*!99999 SELECT 1 */ COMMIT'];

        yield 'commit after a MariaDB comment MySQL skips, or a gated one MariaDB skips' => ['/*M!999999 SELECT 1 */ COMMIT'];
    }

    #[Test]
    public function aRollbackDoesNotUndoAWriteToATableWithoutTransactions(): void
    {
        // The documented limit: MyISAM has no transactions, so its write
        // stays after the rollback, at depth 0 and in a savepoint alike.
        $legacy = $this->wpdb->prefix . 'acme_tx_legacy';
        $this->wpdb->query("CREATE TABLE {$legacy} (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, label VARCHAR(20) NOT NULL) ENGINE=MyISAM");

        try {
            $manager = new WpTransactionManager($this->connection, new NullLogger());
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
        $second = $this->secondConnection();

        try {
            self::assertTrue($second->query('KILL ' . $id));
        } finally {
            $second->close();
        }
    }

    /**
     * A mysqli connection of its own to the site's database: a second wpdb
     * would leave its own placeholder filter on the `query` hook.
     */
    private function secondConnection(): mysqli
    {
        [$host, $port] = array_pad(explode(':', DB_HOST, 2), 2, '3306');
        $connection = mysqli_init();
        self::assertInstanceOf(mysqli::class, $connection);
        self::assertTrue($connection->real_connect($host, DB_USER, DB_PASSWORD, DB_NAME, (int) $port));

        return $connection;
    }

    /**
     * Waits until the other connection's update runs on the server, where it
     * waits for the row lock (a user sees its own sessions there).
     */
    private function awaitALockWait(): void
    {
        for ($i = 0; $i < 100; ++$i) {
            if ((int) $this->wpdb->get_var("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND INFO LIKE 'UPDATE % SET label = ''other 1''%'") > 0) {
                return;
            }

            usleep(50_000);
        }

        self::fail('No transaction waited for the row lock.');
    }

    /**
     * The committed rows, read on a connection of its own.
     */
    private function countOnASecondConnection(): int
    {
        $second = $this->secondConnection();

        try {
            $result = $second->query("SELECT COUNT(*) FROM {$this->table()}");
            self::assertInstanceOf(mysqli_result::class, $result);

            return (int) ($result->fetch_row()[0] ?? -1);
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
