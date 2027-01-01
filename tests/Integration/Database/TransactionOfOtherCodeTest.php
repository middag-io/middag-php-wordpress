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
use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\WordPress\Bus\WpMessengerUninstaller;
use Middag\WordPress\Database\Schema\WpDbDeltaSchemaBuilderAdapter;
use Middag\WordPress\Database\Schema\WpSchemaUpgrader;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Database\WpTransactionManager;
use Middag\WordPress\Exception\WordPressDatabaseException;
use Middag\WordPress\Exception\WpOuterTransactionEndedException;
use Middag\WordPress\Exception\WpTransactionOpenException;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Tests\Integration\Multisite\Fixture\NotesSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use wpdb;

/**
 * Other code opened a transaction straight through `$wpdb`, with `START
 * TRANSACTION` or with `SET autocommit = 0`: ours is a part of it, and a change
 * of the tables does not save it by half. The rows are read on another
 * connection.
 *
 * @internal
 */
final class TransactionOfOtherCodeTest extends TestCase
{
    private wpdb $wpdb;

    private wpdb $reader;

    private WpdbConnectionAdapter $connection;

    private WpTransactionManager $manager;

    /** @var list<string> */
    private array $logged = [];

    /** @var list<string> */
    private array $sent = [];

    private string $errors;

    private false|string $errorLog;

    protected function setUp(): void
    {
        $this->wpdb = $GLOBALS['wpdb'];
        $this->reader = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        unset($this->wpdb->middaglib_autocommit_told);
        $this->reader->query("DROP TABLE IF EXISTS {$this->table()}");
        $this->reader->query("CREATE TABLE {$this->table()} (label VARCHAR(30) NOT NULL) ENGINE=InnoDB");
        $this->connection = $this->plugin('joined_');
        $logger = new class($this->logged) extends AbstractLogger {
            public function __construct(private array &$lines) {}

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->lines[] = strtr((string) $message, ['{plugin}' => (string) ($context['plugin'] ?? '')]);
            }
        };
        $this->manager = new WpTransactionManager($this->connection, $logger, 'joined');
        $this->errors = (string) tempnam(sys_get_temp_dir(), 'joined');
        $this->errorLog = ini_set('error_log', $this->errors);
        add_filter('query', $this->watch(...), 1);
    }

    protected function tearDown(): void
    {
        remove_all_filters('query', 1);
        $this->wpdb->query('ROLLBACK');
        $this->wpdb->query('SET autocommit = 1');
        ini_set('error_log', (string) $this->errorLog);
        unlink($this->errors);

        foreach (['joined_items', 'joined_notes', 'joined_messenger_failures'] as $table) {
            $this->reader->query("DROP TABLE IF EXISTS {$this->wpdb->prefix}{$table}");
        }

        delete_option('joined_schema_version');
        remove_filter('query', [$this->reader, 'remove_placeholder_escape'], 0);
        $this->reader->close();
    }

    /**
     * @param list<string> $saved
     */
    #[Test]
    #[DataProvider('ends')]
    public function whoOpenedTheTransactionDecidesForTheTwo(bool $oursFails, string $theirEnd, array $saved): void
    {
        $this->wpdb->query('START TRANSACTION');
        $this->write('theirs');
        $this->sent = [];

        $returned = $this->manager->executeGraceful(function () use ($oursFails): string {
            $this->write('ours');
            $this->manager->executeAtomic(fn (): int => $this->write('ours inside'));

            if ($oursFails) {
                throw new RuntimeException('ours');
            }

            return 'done';
        });

        self::assertSame($oursFails ? 'ours' : 'done', $returned instanceof RuntimeException ? $returned->getMessage() : $returned);
        self::assertSame([], preg_grep('/^(START|COMMIT|ROLLBACK$|BEGIN)/i', $this->sent), 'nothing that ends or opens a transaction left');
        self::assertSame([], $this->saved(), 'nothing is saved before their end');
        self::assertSame(0, $this->connection->transactionDepth());

        $this->wpdb->query($theirEnd);

        self::assertSame($saved, $this->saved());
        self::assertFalse($this->wpdb->middaglib_transaction_state->joined);

        // With nothing open, the next one is whole again.
        $this->manager->executeAtomic(fn (): int => $this->write('after'));
        self::assertSame([...['after'], ...$saved], $this->saved());
    }

    /** @return iterable<string, array{bool, string, list<string>}> */
    public static function ends(): iterable
    {
        yield 'they save' => [false, 'COMMIT', ['ours', 'ours inside', 'theirs']];

        yield 'they undo' => [false, 'ROLLBACK', []];

        yield 'ours fails and they save' => [true, 'COMMIT', ['theirs']];

        yield 'ours fails and they undo' => [true, 'ROLLBACK', []];
    }

    #[Test]
    public function aSavepointOfTheirsWithTheOldNameTakesNothingFromOurs(): void
    {
        $this->wpdb->query('START TRANSACTION');
        $this->write('theirs');
        $this->wpdb->query('SAVEPOINT wp_adapter_sp_0');

        $this->manager->executeGraceful(function (): never {
            $this->write('ours');
            $this->wpdb->query('SAVEPOINT wp_adapter_sp_0');
            $this->write('ours after');

            throw new RuntimeException('ours');
        });
        $this->wpdb->query('COMMIT');

        self::assertSame(['theirs'], $this->saved());
    }

    #[Test]
    public function theWorkOfAfterTheCommitDoesNotRunAndTheLogNamesThePlugin(): void
    {
        $ran = false;
        $this->wpdb->query('START TRANSACTION');
        $this->manager->executeAtomic(function () use (&$ran): void {
            $this->manager->afterCommit(static function () use (&$ran): void {
                $ran = true;
            });
        });
        $this->wpdb->query('COMMIT');
        $this->manager->executeAtomic(static fn (): null => null);

        self::assertFalse($ran);
        self::assertCount(1, $this->logged);

        // And outside any transaction() of a plugin.
        $this->wpdb->query('START TRANSACTION');
        $this->manager->afterCommit(static function () use (&$ran): void {
            $ran = true;
        });
        $this->wpdb->query('ROLLBACK');
        self::assertFalse($ran);
        self::assertCount(2, $this->logged);
        self::assertSame($this->logged[0], $this->logged[1]);
        self::assertStringContainsString('the plugin "joined"', $this->logged[0]);
        self::assertStringContainsString('queue in the same database', $this->logged[0]);
    }

    /**
     * Their transaction ended inside our work: they must not go on as if it were
     * open, so it is thrown by the graceful call too.
     *
     * @param list<string> $saved
     */
    #[Test]
    #[DataProvider('directEnds')]
    public function whenTheirTransactionEndsInsideOursItIsAlwaysThrown(string $sql, bool $fails, bool $nested, array $saved): void
    {
        $this->wpdb->query('START TRANSACTION');
        $this->write('theirs');
        $shown = $this->wpdb->suppress_errors(true);
        $work = function () use ($sql, $fails): void {
            $this->write('ours');
            $this->wpdb->query(sprintf($sql, $this->table()));

            if ($fails) {
                throw new RuntimeException('ours');
            }
        };

        try {
            $this->manager->executeGraceful($nested ? fn (): mixed => $this->manager->executeAtomic($work) : $work);
            self::fail('They went on as if their transaction were open.');
        } catch (WpOuterTransactionEndedException $ended) {
            self::assertStringContainsString('part of the work may be saved', $ended->getMessage());
        } finally {
            $this->wpdb->suppress_errors($shown);
        }

        self::assertSame(0, $this->connection->transactionDepth());
        self::assertSame($saved, $this->saved());
    }

    /** @return iterable<string, array{string, bool, bool, list<string>}> */
    public static function directEnds(): iterable
    {
        foreach (['COMMIT' => ['ours', 'theirs'], 'ROLLBACK' => [], "ALTER TABLE %s COMMENT = 'x'" => ['ours', 'theirs']] as $sql => $saved) {
            foreach ([false, true] as $fails) {
                foreach ([false, true] as $nested) {
                    yield $sql . ($fails ? ', and ours fails' : '') . ($nested ? ', in an inner one' : '') => [$sql, $fails, $nested, $saved];
                }
            }
        }
    }

    /**
     * They go back to a savepoint of their own inside our work, which takes ours
     * away and leaves their transaction open: it is theirs to save.
     */
    #[Test]
    public function aFailureOfOursNeverUndoesTheirTransaction(): void
    {
        $this->wpdb->query('START TRANSACTION');
        $this->write('theirs');
        $this->wpdb->query('SAVEPOINT of_theirs');
        $shown = $this->wpdb->suppress_errors(true);

        try {
            $this->manager->executeGraceful(function (): void {
                $this->write('ours');
                $this->wpdb->query('ROLLBACK TO SAVEPOINT of_theirs');
            });
            self::fail('Our work is gone, and nobody said it.');
        } catch (WpOuterTransactionEndedException $ended) {
            self::assertStringContainsString('ended or went back', $ended->getMessage());
        } finally {
            $this->wpdb->suppress_errors($shown);
        }

        $this->wpdb->query('COMMIT');
        self::assertSame(['theirs'], $this->saved());
    }

    /** The server undid their work with ours, and only we have the error. */
    #[Test]
    public function aDeadlockInOursIsThrownByTheGracefulCall(): void
    {
        $this->write('one');
        $this->write('two');
        $this->wpdb->query("ALTER TABLE {$this->table()} ADD PRIMARY KEY (label)");
        $this->reader->query('START TRANSACTION');
        // More rows changed: the server chooses the other one to undo.
        $this->reader->query("INSERT INTO {$this->table()} VALUES ('a'), ('b'), ('c'), ('d'), ('e')");
        $this->reader->query("UPDATE {$this->table()} SET label = 'two' WHERE label = 'two'");
        $this->reader->query("SELECT * FROM {$this->table()} WHERE label = 'two' FOR UPDATE");
        $this->wpdb->query('START TRANSACTION');
        $this->write('theirs');
        $this->wpdb->query("SELECT * FROM {$this->table()} WHERE label = 'one' FOR UPDATE");
        $handle = (Closure::bind(static fn (wpdb $wpdb): mixed => $wpdb->dbh, null, wpdb::class))($this->reader);
        $handle->query("UPDATE {$this->table()} SET label = 'one!' WHERE label = 'one'", MYSQLI_ASYNC);
        usleep(300_000);
        $shown = $this->wpdb->suppress_errors(true);

        try {
            $this->manager->executeGraceful(fn (): int => $this->connection->execute("UPDATE {$this->table()} SET label = 'two!' WHERE label = 'two'"));
            self::fail('They went on after the server undid their work.');
        } catch (WpOuterTransactionEndedException $ended) {
            self::assertInstanceOf(WordPressDatabaseException::class, $ended->getPrevious());
        } finally {
            $this->wpdb->suppress_errors($shown);
            $handle->reap_async_query();
            $this->reader->query('ROLLBACK');
        }

        self::assertSame(['one', 'two'], $this->saved());
    }

    #[Test]
    public function withAutocommitOffNothingIsSavedUntilTheirCommitAndTheLogSaysItOnce(): void
    {
        $this->wpdb->query('SET autocommit = 0');
        $this->sent = [];

        foreach (['one', 'two'] as $label) {
            $this->manager->executeAtomic(fn (): int => $this->write($label));
            $this->plugin('other_')->transaction(static fn (): null => null);
        }

        self::assertSame([], preg_grep('/^(START|COMMIT)/i', $this->sent));
        self::assertSame([], $this->saved());
        $this->wpdb->query('COMMIT');
        self::assertSame(['one', 'two'], $this->saved());
        self::assertSame(1, substr_count($this->log(), 'SET autocommit = 0'));
    }

    /**
     * @param Closure(self): mixed $change
     */
    #[Test]
    #[DataProvider('changes')]
    public function aChangeOfTheTablesNeverSavesTheirTransactionByHalf(Closure $change): void
    {
        $this->wpdb->query('START TRANSACTION');
        $this->write('theirs');

        try {
            $change($this);
            self::fail('Their transaction was saved.');
        } catch (WpTransactionOpenException $refused) {
            self::assertStringContainsString('a transaction is open', $refused->getMessage());
        }

        $this->wpdb->query('ROLLBACK');
        self::assertSame([], $this->saved(), 'they still undo their work');

        $change($this);
        self::assertSame('', $this->log());
    }

    /**
     * There one is always open, so a refusal would be for ever.
     *
     * @param Closure(self): mixed $change
     */
    #[Test]
    #[DataProvider('changes')]
    public function withAutocommitOffTheChangeIsSentAndTheLogSaysIt(Closure $change): void
    {
        $this->wpdb->query('SET autocommit = 0');
        $this->write('theirs');

        $change($this);

        self::assertSame(['theirs'], $this->saved());
        self::assertSame(1, substr_count($this->log(), 'SET autocommit = 0'));
    }

    /** @return iterable<string, array{Closure(self): mixed}> */
    public static function changes(): iterable
    {
        yield 'execute()' => [static fn (self $test): mixed => $test->connection->execute("ALTER TABLE {$test->table()} COMMENT = 'y'")];

        yield 'the upgrade' => [static function (self $test): void {
            $test->wpdb->query("DELETE FROM {$test->wpdb->options} WHERE option_name = 'joined_schema_version'");
            wp_cache_delete('alloptions', 'options');
            $test->upgrader()->run();
        }];

        yield 'dbDelta()' => [static fn (self $test): mixed => $test->schema()->createTable($test->builder()->all()['notes'])];

        yield 'dropTable()' => [static fn (self $test): mixed => $test->schema()->dropTable('notes')];

        yield 'the failure table' => [static fn (self $test): mixed => $test->upgrader()->ensureFailureTable()];

        yield 'the removal of the failure table' => [static fn (): mixed => WpMessengerUninstaller::uninstall('joined', 'joined_messenger_failures', 'joined_')];
    }

    #[Test]
    public function aTemporaryTableSavesNothingSoItIsSent(): void
    {
        $this->wpdb->query('START TRANSACTION');
        $this->write('theirs');

        $this->connection->execute("CREATE TEMPORARY TABLE {$this->wpdb->prefix}joined_temporary (id INT)");
        $this->connection->execute("DROP TEMPORARY TABLE {$this->wpdb->prefix}joined_temporary");
        $this->wpdb->query('ROLLBACK');

        self::assertSame([], $this->saved());
    }

    private function plugin(string $prefix): WpdbConnectionAdapter
    {
        return new WpdbConnectionAdapter($this->wpdb, new WpTableNames($this->wpdb, $prefix), null, rtrim($prefix, '_'));
    }

    private function builder(): SchemaBuilder
    {
        return (new SchemaBuilder())->loadFromClasses([NotesSchema::class]);
    }

    private function schema(): WpDbDeltaSchemaBuilderAdapter
    {
        return new WpDbDeltaSchemaBuilderAdapter($this->wpdb, new WpTableNames($this->wpdb, 'joined_'), $this->builder());
    }

    private function upgrader(): WpSchemaUpgrader
    {
        return WpSchemaUpgrader::forPlugin(new WpPluginOptions('/p/joined/joined.php', 'joined', 'joined_', 1, failureTable: true), [NotesSchema::class]);
    }

    private function write(string $label): int
    {
        return $this->connection->execute("INSERT INTO {$this->table()} (label) VALUES (:label)", ['label' => $label]);
    }

    /** @return list<string> */
    private function saved(): array
    {
        return $this->reader->get_col("SELECT label FROM {$this->table()} ORDER BY label");
    }

    private function log(): string
    {
        return (string) file_get_contents($this->errors);
    }

    private function table(): string
    {
        return $this->wpdb->prefix . 'joined_items';
    }

    private function watch(string $query): string
    {
        $this->sent[] = $query;

        return $query;
    }
}
