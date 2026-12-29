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

use Middag\Framework\Exception\MiddagDuplicateRecordException;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Exception\WordPressDatabaseException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;
use wpdb;

/**
 * A write of the library is refused where the server would change it in silence,
 * and the connection keeps the mode that WordPress gave it.
 *
 * @internal
 */
final class WpdbStrictWriteIntegrationTest extends TestCase
{
    private const string LOGICAL = 'middaglib_it_strict';

    private wpdb $wpdb;

    private WpdbConnectionAdapter $adapter;

    private string $table;

    private string $mode;

    protected function setUp(): void
    {
        parent::setUp();

        $wpdb = $GLOBALS['wpdb'];
        self::assertInstanceOf(wpdb::class, $wpdb);
        $this->wpdb = $wpdb;
        $this->mode = (string) $wpdb->get_var('SELECT @@SESSION.sql_mode');
        $this->adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));
        $this->table = $this->adapter->dialect()->table(self::LOGICAL);
        $this->create('InnoDB');
        $this->adapter->insert(self::LOGICAL, ['name' => 'first', 'n' => 1]);
        $wpdb->suppress_errors(true);
    }

    protected function tearDown(): void
    {
        $this->wpdb->suppress_errors(false);
        remove_all_filters('query');
        $this->wpdb->query("SET SESSION sql_mode='{$this->mode}'");
        $this->adapter->execute("DROP TABLE IF EXISTS {$this->table}");
        parent::tearDown();
    }

    /** @param array<string, mixed> $record */
    #[Test]
    #[DataProvider('refused')]
    public function whatTheColumnDoesNotHoldIsRefusedAndNothingIsSaved(array $record, string $column): void
    {
        try {
            $this->adapter->insert(self::LOGICAL, $record);
            self::fail('The write was accepted.');
        } catch (MiddagPersistenceException $exception) {
            $cause = (string) $exception->getPrevious()?->getMessage();
            self::assertMatchesRegularExpression("/['`]{$column}['`]/", $cause);
            self::assertStringNotContainsString('secret', $cause);
        }

        self::assertSame(1, $this->rows());
        self::assertSame($this->mode, $this->wpdb->get_var('SELECT @@SESSION.sql_mode'));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refused(): iterable
    {
        yield 'a required column left out' => [['n' => 1], 'name'];

        yield 'a number out of the range' => [['name' => 'a', 'n' => 999999], 'n'];

        yield 'a text that is no number' => [['name' => 'a', 'n' => 'secret'], 'n'];

        yield 'a date that does not exist' => [['name' => 'a', 'd' => '2026-02-30'], 'd'];

        yield 'a value out of the list' => [['name' => 'a', 'e' => 'secret'], 'e'];
    }

    #[Test]
    #[DataProvider('statements')]
    public function everyStatementThatWritesIsRefusedToo(string $sql): void
    {
        $this->expectException(MiddagPersistenceException::class);

        try {
            $this->adapter->execute(str_replace('{t}', $this->table, $sql));
        } finally {
            self::assertSame(['1:first:1'], $this->content());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function statements(): iterable
    {
        yield 'one row' => ['INSERT INTO {t} (n) VALUES (1)'];

        yield 'the second row' => ["INSERT INTO {t} (name, n) VALUES ('a', 1), ('b', 'x')"];

        yield 'from a select' => ['INSERT INTO {t} (n) SELECT 7'];

        yield 'an insert that updates' => ["INSERT INTO {t} (id, name) VALUES (1, 'a') ON DUPLICATE KEY UPDATE n = 'x'"];

        yield 'a replace' => ['REPLACE INTO {t} (id, n) VALUES (1, 3)'];

        yield 'an update' => ["UPDATE {t} SET n = 'x' WHERE id = 1"];

        yield 'after a comment with nothing in it' => ["--\nINSERT INTO {t} (n) VALUES (1)"];

        yield 'after a comment' => ["/* a */ -- b\n INSERT INTO {t} (n) VALUES (1)"];

        yield 'with a hint of its own' => ['INSERT /*+ NO_ICP({t}) */ INTO {t} (n) VALUES (1)'];
    }

    #[Test]
    public function aRowIsRefusedInATableWithNoTransactions(): void
    {
        $this->create('MyISAM');

        $this->expectException(MiddagPersistenceException::class);
        $this->adapter->execute("INSERT INTO {$this->table} (name, n) VALUES ('a', 1), ('b', 'x')");
    }

    #[Test]
    public function theUpdateOfARecordIsRefusedToo(): void
    {
        $this->expectException(MiddagPersistenceException::class);
        $this->adapter->update(self::LOGICAL, ['id' => 1, 'n' => 999999]);
    }

    #[Test]
    public function aBoolIsANumberInEveryWrite(): void
    {
        $this->adapter->insert(self::LOGICAL, ['name' => 'no', 'n' => false]);
        $this->adapter->insert(self::LOGICAL, ['name' => 'yes', 'n' => true]);
        $this->adapter->execute("INSERT INTO {$this->table} (name, n) VALUES (?, ?)", ['no', false]);
        $this->adapter->update(self::LOGICAL, ['id' => 1, 'n' => false]);

        self::assertSame(['1:first:0', '2:no:0', '3:yes:1', '4:no:0'], $this->content());
    }

    /**
     * HyperDB and LudicrousDB send a statement to the server of its table, which
     * they read in the text that goes to the server.
     */
    #[Test]
    public function aDropInThatReadsTheTableOfTheStatementFindsIt(): void
    {
        $wpdb = new class(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST) extends wpdb {
            /** @var list<string> */
            public array $routed = [];

            public function add_table(string $dataset, string $table): void {}

            public function query($query): bool|int
            {
                $result = parent::query($query);
                $table = $this->get_table_from_query($this->last_query);

                if (preg_match('/\b(?:INSERT|REPLACE|UPDATE)\b/', $this->last_query) === 1) {
                    $this->routed[] = is_string($table) ? $table : 'none';
                }

                // As HyperDB: the count only after a verb that it knows.
                return $result === false || preg_match('/^\s*(?:insert|replace|update|select)\s/i', $this->last_query) === 1 ? $result : true;
            }
        };
        $wpdb->set_prefix($this->wpdb->prefix);
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        $adapter->insert(self::LOGICAL, ['name' => 'ação', 'n' => 1]);
        $adapter->update(self::LOGICAL, ['id' => 2, 'n' => 2]);

        self::assertSame(2, $adapter->execute("REPLACE INTO {$this->table} (id, name) VALUES (?, ?)", [2, 'c']));

        self::assertSame(array_fill(0, 3, $this->table), $wpdb->routed);
        self::assertSame(['1:first:1', '2:c:'], $this->content());
    }

    /** As the one of Query Monitor. */
    #[Test]
    public function aDropInThatOnlyLooksAtTheQueriesIsStrictToo(): void
    {
        $wpdb = new class(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST) extends wpdb {
            /** @var list<string> */
            public array $seen = [];
        };
        $wpdb->set_prefix($this->wpdb->prefix);
        $wpdb->suppress_errors(true);

        $this->expectException(MiddagPersistenceException::class);
        (new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, '')))->insert(self::LOGICAL, ['n' => 1]);
    }

    #[Test]
    public function whatIsRightIsSavedWithItsIdAndItsCount(): void
    {
        self::assertSame(2, $this->adapter->insert(self::LOGICAL, ['name' => 'ação']));
        self::assertSame(2, $this->wpdb->insert_id);
        self::assertSame(2, $this->adapter->execute("INSERT INTO {$this->table} (name) VALUES (?), (?)", ['c', '日本']));
        self::assertSame(3, $this->wpdb->insert_id);
        self::assertSame(2, $this->wpdb->rows_affected);
        self::assertSame(3, $this->adapter->execute("UPDATE {$this->table} SET n = 5 WHERE id > 1"));
        self::assertSame(1, $this->adapter->execute("INSERT INTO {$this->table} (id, name) VALUES (9, 'n') ON DUPLICATE KEY UPDATE n = 1"));
        self::assertSame(0, $this->adapter->execute("INSERT IGNORE INTO {$this->table} (id, name) VALUES (9, 'n')"));
        self::assertSame(['1:first:1', '2:ação:5', '3:c:5', '4:日本:5', '9:n:'], $this->content());
    }

    #[Test]
    public function theCauseHasTheNumberAndNoValue(): void
    {
        foreach ([1054 => 'INSERT INTO {t} (secret) VALUES (1)', 1062 => "INSERT INTO {t} (id, name) VALUES (1, 'secret')"] as $number => $sql) {
            try {
                $this->adapter->execute(str_replace('{t}', $this->table, $sql));
                self::fail('The write was accepted.');
            } catch (MiddagPersistenceException $exception) {
                $cause = $exception;

                while ($cause->getPrevious() instanceof Throwable) {
                    $cause = $cause->getPrevious();
                }

                self::assertSame($number, $cause->getCode());
                self::assertStringNotContainsString('secret', $cause->getMessage());
            }
        }
    }

    /** wpdb finds that a table takes raw bytes by reading its name in the statement. */
    #[Test]
    public function rawBytesAreSavedInAColumnThatTakesThem(): void
    {
        $bytes = "\x00\xFF\xFE\x80";
        $table = "{$this->table}_bytes";
        $this->adapter->execute("DROP TABLE IF EXISTS {$table}");
        $this->adapter->execute("CREATE TABLE {$table} (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, b BLOB NULL) ENGINE=InnoDB");

        try {
            $this->adapter->execute("INSERT INTO {$table} (b) VALUES (?)", [$bytes]);
            $this->adapter->insert(self::LOGICAL . '_bytes', ['b' => $bytes]);

            self::assertSame([$bytes, $bytes], array_column($this->adapter->fetchAll("SELECT b FROM {$table}"), 'b'));
        } finally {
            $this->adapter->execute("DROP TABLE {$table}");
        }
    }

    #[Test]
    public function bytesThatAreNoTextAreRefusedByWordPressAsBefore(): void
    {
        $this->expectException(MiddagPersistenceException::class);
        $this->adapter->execute("INSERT INTO {$this->table} (name) VALUES (?)", ["\xFF\xFE"]);
    }

    /** The write of another plugin, even inside ours, runs in the mode of the connection. */
    #[Test]
    public function aWriteOfTheHostIsNotTouched(): void
    {
        $seen = [];
        $inside = false;
        add_filter('query', function (string $query) use (&$seen, &$inside): string {
            $seen[] = $query;

            if (!$inside) {
                $inside = true;
                self::assertSame(1, $this->wpdb->query("INSERT INTO {$this->table} (n) VALUES (99999)"));
            }

            return $query;
        });

        $this->adapter->insert(self::LOGICAL, ['name' => 'ours']);
        self::assertSame(1, $this->wpdb->query("INSERT INTO {$this->table} (n) VALUES (99999)"));

        self::assertStringNotContainsString('sql_mode', implode("\n", $seen));
        self::assertSame(['1:first:1', '2::127', '3:ours:', '4::127'], $this->content());
    }

    #[Test]
    public function theOtherModesOfTheConnectionHoldInTheWrite(): void
    {
        $this->wpdb->query("SET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO'");
        $adapter = new WpdbConnectionAdapter($this->wpdb, new WpTableNames($this->wpdb, ''));
        $adapter->insert(self::LOGICAL, ['id' => 0, 'name' => 'zero']);

        self::assertSame(['0:zero:', '1:first:1'], $this->content());
    }

    #[Test]
    public function theHintOfTheStatementHoldsBesideOurs(): void
    {
        self::assertSame(1, $this->adapter->execute("INSERT /*+ SET_VAR(sort_buffer_size=65536) */ INTO {$this->table} (name) VALUES ('hinted')"));
        self::assertSame(['1:first:1', '2:hinted:'], $this->content());
    }

    #[Test]
    public function noFilterStaysAfterTheWrite(): void
    {
        $filters = static fn (): int => array_sum(array_map(count(...), $GLOBALS['wp_filter']['query']->callbacks ?? []));
        $before = $filters();

        $this->adapter->insert(self::LOGICAL, ['name' => 'ours']);

        self::assertSame($before, $filters());
    }

    /** WordPress refuses it with no word of the server, which still has the error of the statement before. */
    #[Test]
    public function theNumberIsOfTheErrorThatIsTold(): void
    {
        try {
            $this->adapter->insert(self::LOGICAL, ['id' => 1, 'name' => 'again']);
            self::fail('The server took it.');
        } catch (MiddagDuplicateRecordException $refused) {
            self::assertSame(1062, $refused->getPrevious()?->getCode());
        }

        try {
            $this->adapter->insert(self::LOGICAL, ['name' => "\xFF\xFE"]);
            self::fail('WordPress took it.');
        } catch (WordPressDatabaseException $refused) {
            self::assertSame([0, 0], [$refused->getCode(), $refused->getPrevious()?->getCode()]);
            self::assertStringContainsString('failed: name.', (string) $refused->getPrevious()?->getMessage());
        }
    }

    private function create(string $engine): void
    {
        $this->adapter->execute("DROP TABLE IF EXISTS {$this->table}");
        $this->adapter->execute("CREATE TABLE {$this->table} (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(20) NOT NULL, n TINYINT NULL, d DATE NULL, e ENUM('x', 'y') NULL) ENGINE={$engine} DEFAULT CHARSET=utf8mb4");
    }

    private function rows(): int
    {
        return count($this->content());
    }

    /** @return list<string> */
    private function content(): array
    {
        return array_map(static fn (array $row): string => "{$row['id']}:{$row['name']}:{$row['n']}", $this->adapter->fetchAll("SELECT id, name, n FROM {$this->table} ORDER BY id"));
    }
}
