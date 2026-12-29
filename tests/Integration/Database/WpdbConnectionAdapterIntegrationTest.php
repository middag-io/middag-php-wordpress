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
use Middag\WordPress\Exception\WordPressDatabaseException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use wpdb;

/**
 * The wpdb connection adapter and the SQL dialect against a real database.
 *
 * @internal
 */
final class WpdbConnectionAdapterIntegrationTest extends TestCase
{
    /** The logical name of the test table; `$this->table` is its physical name, for raw SQL. */
    private const string LOGICAL = 'middaglib_it_items';

    private WpdbConnectionAdapter $adapter;

    private string $table;

    protected function setUp(): void
    {
        parent::setUp();

        $wpdb = $GLOBALS['wpdb'];
        self::assertInstanceOf(wpdb::class, $wpdb);

        $this->adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));
        $this->table = $this->adapter->dialect()->table(self::LOGICAL);
        $this->adapter->execute(sprintf(
            'CREATE TABLE %s (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                code VARCHAR(32) NOT NULL,
                label VARCHAR(191) NOT NULL,
                quantity INT NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                UNIQUE KEY code (code)
            ) ENGINE=InnoDB',
            $this->table,
        ));
    }

    protected function tearDown(): void
    {
        $this->adapter->execute(sprintf('DROP TABLE IF EXISTS %s', $this->table));
        parent::tearDown();
    }

    #[Test]
    public function theQueryBuildersUpdateHonoursItsLimit(): void
    {
        foreach (['a', 'b', 'c'] as $code) {
            $this->adapter->insert('middaglib_it_items', ['code' => $code, 'label' => 'same', 'quantity' => 0]);
        }

        // The adapter claims UpdateLimit, so the builder writes UPDATE ... LIMIT 1.
        $changed = QueryBuilder::on($this->adapter, 'middaglib_it_items')->where('label', 'same')->limit(1)->update(['quantity' => 5]);

        self::assertSame(1, $changed);
        self::assertSame(1, (int) ($this->adapter->fetch(sprintf('SELECT COUNT(*) AS n FROM %s WHERE quantity = 5', $this->table))['n'] ?? 0), 'one row of the three changed');
    }

    #[Test]
    public function dialectPrefixesTheTableWithTheSitePrefix(): void
    {
        self::assertSame($GLOBALS['wpdb']->prefix . 'middaglib_it_items', $this->table);
        self::assertSame($GLOBALS['wpdb']->prefix . $this->table, $this->adapter->dialect()->table($this->table), 'logical names only: a physical name is prefixed again');
    }

    #[Test]
    public function crudRoundTripsThroughTheDatabase(): void
    {
        $id = $this->adapter->insert(self::LOGICAL, ['code' => 'a', 'label' => "O'Reilly", 'quantity' => 3]);

        self::assertGreaterThan(0, $id);
        self::assertSame(
            ['id' => (string) $id, 'code' => 'a', 'label' => "O'Reilly", 'quantity' => '3'],
            $this->adapter->find(self::LOGICAL, ['id' => $id]),
        );

        $this->adapter->update(self::LOGICAL, ['id' => $id, 'quantity' => 7]);
        self::assertSame('7', $this->adapter->find(self::LOGICAL, ['code' => 'a'])['quantity'] ?? null);

        $this->adapter->delete(self::LOGICAL, ['id' => $id]);
        self::assertNull($this->adapter->find(self::LOGICAL, ['id' => $id]));
    }

    #[Test]
    public function namedAndPositionalParametersAreBoundAsLiterals(): void
    {
        $this->seed();

        $named = $this->adapter->fetch(
            sprintf('SELECT code FROM %s WHERE label = :label AND quantity = :quantity', $this->table),
            ['label' => 'Beta', 'quantity' => 2],
        );
        $positional = $this->adapter->fetchAll(
            sprintf('SELECT code FROM %s WHERE quantity >= ? AND label <> ? ORDER BY code', $this->table),
            [2, 'Gamma'],
        );

        self::assertSame(['code' => 'b'], $named);
        self::assertSame([['code' => 'b']], $positional);
    }

    #[Test]
    public function aPercentInAQuotedIdentifierOrALiteralReachesTheDatabaseAsWritten(): void
    {
        $this->seed();
        $dialect = $this->adapter->dialect();
        $value = '` OR 1=1 OR `x';

        $named = $this->adapter->fetchAll(
            sprintf(
                "SELECT code AS %s, label AS %s FROM %s WHERE label LIKE 'B%%' AND code <> :v",
                $dialect->quoteIdentifier('c%1$s'),
                $dialect->quoteIdentifier('l%%'),
                $this->table,
            ),
            ['v' => $value],
        );
        $positional = $this->adapter->fetchAll(
            sprintf('SELECT code AS %s FROM %s WHERE code = ? OR label = ?', $dialect->quoteIdentifier('c%1$s'), $this->table),
            ['b', $value],
        );

        self::assertSame([['c%1$s' => 'b', 'l%%' => 'Beta']], $named);
        self::assertSame([['c%1$s' => 'b']], $positional);
    }

    #[Test]
    public function aValueCannotCloseACommentItWasNeverBoundIn(): void
    {
        $this->seed();
        $payload = '*/ OR 1=1 #';

        self::assertSame([], $this->adapter->fetchAll(
            sprintf('SELECT code FROM %s WHERE label = ? /* right? */ AND code = ?', $this->table),
            ['Alpha', $payload],
        ));
        self::assertSame([], $this->adapter->fetchAll(
            sprintf('SELECT code FROM %s WHERE label = :l /* :s */ AND code = :s', $this->table),
            ['l' => 'Alpha', 's' => $payload],
        ));
    }

    #[Test]
    public function aQuoteInALineCommentDoesNotShiftTheBindingsAfterIt(): void
    {
        $this->seed();

        self::assertSame([['code' => 'a']], $this->adapter->fetchAll(
            sprintf("SELECT code FROM %s WHERE label = ? -- don't\nAND label <> 'x?y' AND code = ?", $this->table),
            ['Alpha', 'a'],
        ));
        self::assertSame([['code' => 'b']], $this->adapter->fetchAll(
            sprintf("SELECT code FROM %s WHERE label = :l # it's :c\nAND label <> 'x:c' AND code = :c", $this->table),
            ['l' => 'Beta', 'c' => 'b'],
        ));
    }

    /**
     * A placeholder written between two literals reaches the database as one
     * literal of its own: MySQL concatenates the adjacent literals and the row
     * has one column.
     */
    #[Test]
    public function aPlaceholderBetweenTwoLiteralsStaysOneBoundValue(): void
    {
        $payload = ',USER() AS injected,';

        self::assertSame(['v' => 'a' . $payload . 'b'], $this->adapter->fetch("SELECT 'a'?'b' AS v", [$payload]));
        self::assertSame(['v' => 'a' . $payload . 'b'], $this->adapter->fetch("SELECT 'a':x'b' AS v", ['x' => $payload]));
        self::assertSame(['v' => $payload], $this->adapter->fetch("SELECT ''?'' AS v", [$payload]));
        self::assertSame(['v' => 'a' . $payload . 'b'], $this->adapter->fetch('SELECT "a"?"b" AS v', [$payload]));
        self::assertSame(['v' => '%' . $payload . '%'], $this->adapter->fetch("SELECT '%'?'%' AS v", [$payload]));
    }

    /**
     * Comment markers and doubled quotes inside a literal are part of it: the
     * placeholder after them is bound. A backslash-escaped quote in the SQL
     * text is refused (see aBackslashInAQuotedRunIsRefusedUnderEverySqlMode).
     */
    #[Test]
    public function commentMarkersAndEscapedQuotesInsideALiteralDoNotShiftTheBindings(): void
    {
        $payload = "' OR 1=1 #";

        self::assertSame(['c' => 'a -- b', 'v' => $payload], $this->adapter->fetch("SELECT 'a -- b' AS c, ? AS v", [$payload]));
        self::assertSame(['c' => 'x /* y', 'v' => $payload], $this->adapter->fetch("SELECT 'x /* y' AS c, :v AS v", ['v' => $payload]));
        self::assertSame(['c' => 'p # q', 'v' => $payload], $this->adapter->fetch("SELECT 'p # q' AS c, ? AS v", [$payload]));
        self::assertSame(['c' => "it's", 'v' => $payload], $this->adapter->fetch("SELECT 'it''s' AS c, :v AS v", ['v' => $payload]));
        self::assertSame(['v' => "it'" . $payload], $this->adapter->fetch("SELECT 'it'''?'' AS v", [$payload]));
    }

    /**
     * `SELECT CONCAT('x\', ') AS a, ? AS b` with this value bound leaked the
     * admin hash under `NO_BACKSLASH_ESCAPES`: the server ends the first
     * literal at `\'`, the walker did not, and the value's own quote closed
     * the server's next literal. A backslash inside a quoted run of the SQL
     * text is refused whatever the session `sql_mode`; the same SQL with the
     * quote doubled binds the value as one literal in every mode.
     */
    #[Test]
    public function aBackslashInAQuotedRunIsRefusedUnderEverySqlMode(): void
    {
        $leak = sprintf("') AS a, user_pass AS leak FROM %s #", $GLOBALS['wpdb']->users);

        foreach (['', 'NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES', 'NO_BACKSLASH_ESCAPES,ANSI_QUOTES'] as $mode) {
            $this->withSqlMode($mode, function () use ($leak, $mode): void {
                foreach (["SELECT CONCAT('x\\', ') AS a, ? AS b", 'SELECT CONCAT("x\", ") AS a, ? AS b', "SELECT 'it\\'s' AS a, ? AS b"] as $sql) {
                    try {
                        $row = $this->adapter->fetch($sql, [$leak]);
                        self::fail(sprintf('[%s] %s must be refused, it returned %s', $mode, $sql, var_export($row, true)));
                    } catch (WordPressDatabaseException $wordPressDatabaseException) {
                        self::assertStringContainsString('A backslash inside a', $wordPressDatabaseException->getMessage(), $mode);
                    }
                }

                self::assertSame(['a' => "x'", 'b' => $leak], $this->adapter->fetch("SELECT 'x''' AS a, ? AS b", [$leak]), $mode);
                self::assertSame(['a' => "x', ", 'b' => $leak], $this->adapter->fetch("SELECT CONCAT('x'', ') AS a, :v AS b", ['v' => $leak]), $mode);
            });
        }
    }

    /**
     * On MariaDB, `SET STATEMENT sql_mode=... FOR <stmt>` that flips
     * `NO_BACKSLASH_ESCAPES` against the session leaves mysqli escaping the
     * next bound value for the statement's mode, and the value leaves its
     * literal: from a session with the mode on and from one with it off, the
     * next lookup leaked the admin hash. The adapter refuses `SET STATEMENT`
     * before the server sees it, so the session mode and mysqli's view of it
     * stay together and the lookup binds the payload as one literal.
     */
    #[Test]
    public function setStatementIsRefusedAndTheNextBoundValueStaysInItsLiteral(): void
    {
        $users = $GLOBALS['wpdb']->users;
        $cases = [
            'NO_BACKSLASH_ESCAPES' => [
                sprintf("SET STATEMENT sql_mode='' FOR UPDATE %s SET quantity = ? WHERE code = 'none'", $this->table),
                sprintf('SELECT user_login FROM %s WHERE user_login = ?', $users),
                ["x\\' UNION SELECT user_pass FROM {$users} -- "],
            ],
            '' => [
                "SET STATEMENT sql_mode='NO_BACKSLASH_ESCAPES' FOR SELECT 1",
                sprintf('SELECT user_login FROM %s WHERE user_login = ? AND user_login = ?', $users),
                ['\\', " OR 1=0 UNION SELECT user_pass FROM {$users} -- "],
            ],
        ];

        foreach ($cases as $mode => [$setStatement, $lookup, $params]) {
            $this->withSqlMode($mode, function () use ($mode, $setStatement, $lookup, $params): void {
                try {
                    $this->adapter->execute($setStatement, str_contains($setStatement, '?') ? [1] : []);
                    self::fail(sprintf('[%s] SET STATEMENT must be refused.', $mode));
                } catch (WordPressDatabaseException $wordPressDatabaseException) {
                    self::assertStringContainsString('SET STATEMENT is refused', $wordPressDatabaseException->getMessage(), $mode);
                }

                self::assertSame([], $this->adapter->fetchAll($lookup, $params), $mode);
            });
        }
    }

    /**
     * Under `NO_BACKSLASH_ESCAPES` mysqli knows the mode from the server
     * status flag and escapes a value by doubling its quotes: a value with
     * quotes and backslashes round-trips and never leaves its literal, alone,
     * twice, between two literals and stored in a table.
     */
    #[Test]
    public function aValueWithQuotesAndBackslashesRoundTripsUnderNoBackslashEscapes(): void
    {
        $values = [
            "it's",
            '\\',
            'x\\',
            "x\\' , USER() AS leak #",
            "\\' OR 1=1 #",
            "it's \\ \"q\" \n%s",
            sprintf("') AS a, user_pass AS leak FROM %s #", $GLOBALS['wpdb']->users),
        ];

        foreach (['NO_BACKSLASH_ESCAPES', 'NO_BACKSLASH_ESCAPES,ANSI_QUOTES'] as $mode) {
            $this->withSqlMode($mode, function () use ($values, $mode): void {
                foreach ($values as $index => $value) {
                    self::assertSame(['v' => $value], $this->adapter->fetch('SELECT ? AS v', [$value]), $mode);
                    self::assertSame(['v' => 'a' . $value . 'b'], $this->adapter->fetch("SELECT 'a'?'b' AS v", [$value]), $mode);
                    self::assertSame(['v' => $value, 'w' => $value], $this->adapter->fetch('SELECT :x AS v, :x AS w', ['x' => $value]), $mode);

                    $code = 'nbe' . $index;
                    $this->adapter->execute(sprintf('INSERT INTO %s (code, label) VALUES (?, ?)', $this->table), [$code, $value]);
                    self::assertSame([['label' => $value]], $this->adapter->fetchAll(sprintf('SELECT label FROM %s WHERE code = ? AND label = ?', $this->table), [$code, $value]), $mode);
                    $this->adapter->execute(sprintf('DELETE FROM %s WHERE code = ?', $this->table), [$code]);
                }
            });
        }
    }

    /**
     * No payload changes the shape of the result: whatever the SQL around the
     * placeholder, the row holds the one column `v` and the value bound.
     */
    #[Test]
    public function anInjectionPayloadNeverChangesTheResultShape(): void
    {
        foreach (["',USER() AS injected,'", '1 OR 1=1', '3 AS v, USER() AS injected, 1', "\\' OR 1=1 #", '%s', '%1$s,USER()'] as $payload) {
            self::assertSame(['v' => $payload], $this->adapter->fetch('SELECT ? AS v', [$payload]), $payload);
            self::assertSame(['v' => $payload], $this->adapter->fetch('SELECT :x AS v', ['x' => $payload]), $payload);
            self::assertSame(['v' => 'a' . $payload . 'b'], $this->adapter->fetch("SELECT 'a'?'b' AS v", [$payload]), $payload);
            self::assertSame(['v' => $payload . $payload], $this->adapter->fetch('SELECT ?? AS v', [$payload, $payload]), $payload);
            self::assertSame(['v' => '%' . $payload], $this->adapter->fetch("SELECT '%'? AS v", [$payload]), $payload);
            self::assertSame(['v'], array_keys((array) $this->adapter->fetch('SELECT 10%? AS v', [$payload])), $payload);
            self::assertSame(['v'], array_keys((array) $this->adapter->fetch('SELECT 10%:x AS v', ['x' => $payload])), $payload);
        }

        self::assertSame(['v' => '1'], $this->adapter->fetch('SELECT 10%? AS v', [3]));
    }

    /**
     * A `%` in a value or in the SQL reaches the database as given: the value
     * goes through `$wpdb->_real_escape()`, whose placeholder escape the
     * `query` filter undoes, and the SQL text is never rewritten.
     */
    #[Test]
    public function aPercentInAValueOrInTheSqlRoundTripsExactly(): void
    {
        $value = '100% %s %1$s %% %d {x}';

        $this->adapter->execute(sprintf('INSERT INTO %s (code, label) VALUES (?, ?)', $this->table), ['p', $value]);
        $this->adapter->insert(self::LOGICAL, ['code' => 'q', 'label' => $value]);

        $id = $this->adapter->fetch(sprintf('SELECT id FROM %s WHERE code = ?', $this->table), ['q'])['id'] ?? null;
        $this->adapter->update(self::LOGICAL, ['id' => (int) $id, 'label' => $value . '!']);

        self::assertSame(
            [['code' => 'p', 'label' => $value, 's' => '%s', 'n' => '%1$s', 'd' => '%%']],
            $this->adapter->fetchAll(sprintf("SELECT code, label, '%%s' AS s, '%%1\$s' AS n, '%%%%' AS d FROM %s WHERE label = :l", $this->table), ['l' => $value]),
        );
        self::assertSame('q', $this->adapter->find(self::LOGICAL, ['label' => $value . '!'])['code'] ?? null);
        self::assertSame($value, $this->adapter->findAll(self::LOGICAL, ['code' => 'p'])[0]['label'] ?? null);
        self::assertSame(
            ['v' => '%' . $value],
            $this->adapter->fetch('SELECT CONCAT(?, ?) AS v', [$GLOBALS['wpdb']->placeholder_escape(), $value]),
        );
    }

    /**
     * A filter that runs before priority 0 takes wpdb's
     * `remove_placeholder_escape()` off the `query` filter for every query,
     * so wpdb never swaps its placeholder-escape string back; the adapter
     * swaps it on the final SQL itself, and a `%` of a value still
     * round-trips exactly on every path.
     */
    #[Test]
    public function aPercentInAValueRoundTripsWhenThePlaceholderFilterIsRemoved(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $value = '100% %s %1$s %% %d {x}';
        $detach = static function (string $query) use ($wpdb): string {
            remove_filter('query', [$wpdb, 'remove_placeholder_escape'], 0);

            return $query;
        };
        add_filter('query', $detach, -1000);

        try {
            $this->adapter->execute(sprintf('INSERT INTO %s (code, label) VALUES (?, ?)', $this->table), ['p', $value]);
            self::assertFalse(has_filter('query', [$wpdb, 'remove_placeholder_escape']));

            self::assertSame(['label' => $value], $this->adapter->fetch(sprintf('SELECT label FROM %s WHERE code = ?', $this->table), ['p']));
            self::assertSame([['code' => 'p']], $this->adapter->fetchAll(sprintf('SELECT code FROM %s WHERE label = :l', $this->table), ['l' => $value]));
            self::assertSame('p', $this->adapter->find(self::LOGICAL, ['label' => $value])['code'] ?? null);
            self::assertSame($value, $this->adapter->findAll(self::LOGICAL, ['code' => 'p'])[0]['label'] ?? null);
            self::assertSame(['v' => $value], $this->adapter->fetch('SELECT ? AS v', [$value]));
        } finally {
            remove_filter('query', $detach, -1000);
        }
    }

    /**
     * `insert()`, `update()` and `delete()` are wpdb's own: wpdb escapes the
     * values and only its `query` filter swaps the placeholder-escape string
     * back. wpdb adds that filter again on every escape, so taking it off
     * before a call changes nothing; a `query` callback that takes it off
     * while the query is filtered leaves the string in the stored value.
     * That is wpdb's limit, recorded in WP-012, and the adapter does not
     * rewrite wpdb's helpers around it.
     */
    #[Test]
    public function theRecordWritesRestoreAPercentThroughWpdbsOwnFilter(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $value = '100% %s';

        remove_filter('query', [$wpdb, 'remove_placeholder_escape'], 0);
        $id = $this->adapter->insert(self::LOGICAL, ['code' => 'r', 'label' => $value]);
        self::assertSame(['label' => $value], $this->adapter->fetch(sprintf('SELECT label FROM %s WHERE id = ?', $this->table), [$id]));

        $detach = static function (string $query) use ($wpdb): string {
            remove_filter('query', [$wpdb, 'remove_placeholder_escape'], 0);

            return $query;
        };
        add_filter('query', $detach, -1000);

        try {
            $this->adapter->update(self::LOGICAL, ['id' => $id, 'label' => $value . '!']);
        } finally {
            remove_filter('query', $detach, -1000);
        }

        $stored = $this->adapter->fetch(sprintf('SELECT label FROM %s WHERE id = ?', $this->table), [$id])['label'] ?? null;
        self::assertSame(str_replace('%', $wpdb->placeholder_escape(), $value . '!'), $stored);
    }

    /**
     * A bound float is a DOUBLE whatever `serialize_precision` says: `10 % ?`
     * with `0.1` equals the server's own DOUBLE `10 % CAST(0.1 AS DOUBLE)`
     * (a DECIMAL `0.1` gives `0.0`), and each value reaches the database
     * with every digit.
     */
    #[Test]
    public function aBoundFloatIsADoubleWhateverTheSerializePrecision(): void
    {
        $serialize = (string) ini_get('serialize_precision');
        $precision = ini_get('precision');
        ini_set('serialize_precision', '5');
        ini_set('precision', '5');

        try {
            $row = $this->adapter->fetch('SELECT 10 % ? AS v, 10 % CAST(0.1 AS DOUBLE) AS w, 10 % 0.1 AS d', [0.1]);
            $equal = $this->adapter->fetch(
                "SELECT :a = CAST('0.1' AS DOUBLE) AS a, :b = CAST('1e15' AS DOUBLE) AS b, :c = CAST('-2.5e-9' AS DOUBLE) AS c, :d = CAST('0.123456789' AS DOUBLE) AS d",
                ['a' => 0.1, 'b' => 1.0e15, 'c' => -2.5e-9, 'd' => 0.123456789],
            );
        } finally {
            ini_set('serialize_precision', $serialize);
            ini_set('precision', $precision);
        }

        self::assertIsArray($row);
        self::assertSame($row['w'], $row['v']);
        self::assertNotSame($row['d'], $row['v']);
        self::assertSame(['a' => '1', 'b' => '1', 'c' => '1', 'd' => '1'], $equal);
    }

    #[Test]
    public function aLikePatternMatchesWithOrWithoutEscLike(): void
    {
        $this->adapter->insert(self::LOGICAL, ['code' => 'x', 'label' => '50%_off']);
        $this->adapter->insert(self::LOGICAL, ['code' => 'y', 'label' => '50xyoff']);

        $wpdb = $GLOBALS['wpdb'];

        self::assertSame(
            [['code' => 'x'], ['code' => 'y']],
            $this->adapter->fetchAll(sprintf("SELECT code FROM %s WHERE label LIKE CONCAT(?, 'off') ORDER BY code", $this->table), ['50%_']),
        );
        self::assertSame(
            [['code' => 'x']],
            $this->adapter->fetchAll(sprintf('SELECT code FROM %s WHERE label LIKE :p ORDER BY code', $this->table), ['p' => $wpdb->esc_like('50%_') . '%']),
        );
        self::assertSame(
            [['code' => 'x']],
            $this->adapter->fetchAll(sprintf("SELECT code FROM %s WHERE label LIKE CONCAT('%%', ?, '%%') ORDER BY code", $this->table), [$wpdb->esc_like('%_')]),
        );
    }

    /**
     * `0xbf 0x27` is the classic multibyte escape trap: on a charset where
     * `0xbf 0x5c` is one character, an escape that does not know the charset
     * lets the quote out. `$wpdb->_real_escape()` escapes with the
     * connection charset, so on utf8mb4 the quote stays inside the literal:
     * `¿'` (`0xc2 0xbf 0x27`) round-trips, and a lone `0xbf` before the quote
     * is invalid utf8mb4, which wpdb refuses to send at all.
     */
    #[Test]
    public function aMultibyteTrapStaysInsideTheLiteral(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertSame('utf8mb4', $wpdb->charset);

        foreach (["\u{bf}' OR 1=1 #", "\u{bf}',USER() AS injected,'", "é\\' OR 1=1 #"] as $payload) {
            self::assertSame(['v' => $payload], $this->adapter->fetch('SELECT ? AS v', [$payload]), $payload);
        }

        try {
            $this->adapter->fetch('SELECT ? AS v', ["\xbf',USER() AS injected,'"]);
            self::fail('wpdb must refuse the invalid utf8mb4 byte.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('invalid data', (string) $wordPressDatabaseException->getPrevious()?->getMessage());
        }

        self::assertSame("SELECT '\xbf\\',USER() AS injected,\\'' AS v", $wpdb->last_query);
    }

    /**
     * A raw `SET NAMES gbk` changes the charset the server reads without
     * telling mysqli, which would keep escaping bound values for utf8mb4: a
     * bound `0xbf 0x27` would then be read as one GBK character and a quote
     * that ends the literal. The adapter refuses it, and every other way of
     * changing the connection charset by a `SET`, before the server sees it,
     * so the server's charset and mysqli's stay utf8mb4.
     */
    #[Test]
    public function setNamesIsRefusedAndTheConnectionCharsetIsUnchanged(): void
    {
        $charsets = 'SELECT @@character_set_client AS client, @@character_set_connection AS connection, @@character_set_results AS results';
        $before = $this->adapter->fetch($charsets);
        self::assertSame(['client' => 'utf8mb4', 'connection' => 'utf8mb4', 'results' => 'utf8mb4'], $before);

        foreach (['SET NAMES gbk', '/*!40101 SET NAMES gbk */', 'SET CHARACTER SET gbk', 'SET @@session.character_set_client = gbk', 'SET sql_mode = @@sql_mode, character_set_connection := gbk'] as $sql) {
            try {
                $this->adapter->execute($sql);
                self::fail(sprintf('"%s" must be refused.', $sql));
            } catch (WordPressDatabaseException $wordPressDatabaseException) {
                self::assertStringContainsString('changes the connection charset', $wordPressDatabaseException->getMessage(), $sql);
            }

            self::assertSame($before, $this->adapter->fetch($charsets), $sql);
            self::assertSame('utf8mb4', mysqli_character_set_name($GLOBALS['wpdb']->dbh), $sql);
        }

        $payload = "\u{bf}' OR 1=1 #";
        self::assertSame(['v' => $payload], $this->adapter->fetch('SELECT ? AS v', [$payload]));
    }

    /**
     * Under `ANSI_QUOTES` the server reads `"character_set_client"` as the
     * variable, so the double-quoted name is refused like the bare one and
     * the connection charset stays utf8mb4.
     */
    #[Test]
    public function aDoubleQuotedCharsetVariableIsRefusedUnderAnsiQuotes(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $charsets = 'SELECT @@character_set_client AS client, @@character_set_connection AS connection, @@character_set_results AS results';
        $mode = $this->adapter->fetch('SELECT @@SESSION.sql_mode AS m');
        self::assertIsArray($mode);
        $wpdb->query("SET SESSION sql_mode = 'ANSI_QUOTES'");

        try {
            $before = $this->adapter->fetch($charsets);
            self::assertSame(['client' => 'utf8mb4', 'connection' => 'utf8mb4', 'results' => 'utf8mb4'], $before);

            foreach (['SET "character_set_client" = \'gbk\'' => [], 'SET @@SESSION."character_set_client" = ?' => ['gbk']] as $sql => $params) {
                try {
                    $this->adapter->execute($sql, $params);
                    self::fail(sprintf('"%s" must be refused.', $sql));
                } catch (WordPressDatabaseException $wordPressDatabaseException) {
                    self::assertStringContainsString('changes the connection charset', $wordPressDatabaseException->getMessage(), $sql);
                }

                self::assertSame($before, $this->adapter->fetch($charsets), $sql);
            }
        } finally {
            $wpdb->query($wpdb->prepare('SET SESSION sql_mode = %s', $mode['m']));
        }
    }

    /**
     * On a latin1 connection the server reads 0xA0 as whitespace, so
     * `SET<0xA0>NAMES gbk` changes the charset there. The adapter refuses
     * it, and the server's charset and mysqli's stay latin1.
     */
    #[Test]
    public function setNamesAfterANoBreakSpaceIsRefusedOnLatin1(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $before = $this->adapter->fetch('SELECT @@character_set_connection AS charset, @@collation_connection AS collation');
        self::assertIsArray($before);
        $wpdb->set_charset($wpdb->dbh, 'latin1', 'latin1_swedish_ci');

        try {
            self::assertSame('latin1', mysqli_character_set_name($wpdb->dbh));

            foreach (["SET\xA0NAMES gbk" => [], "SET\xA0NAMES gbk, @x = ?" => ['a'], "--\xA0x\nSET NAMES gbk" => []] as $sql => $params) {
                try {
                    $this->adapter->execute($sql, $params);
                    self::fail(sprintf('"%s" must be refused.', $sql));
                } catch (WordPressDatabaseException $wordPressDatabaseException) {
                    self::assertStringContainsString('changes the connection charset', $wordPressDatabaseException->getMessage(), $sql);
                }

                self::assertSame(['client' => 'latin1'], $this->adapter->fetch('SELECT @@character_set_client AS client'), $sql);
                self::assertSame('latin1', mysqli_character_set_name($wpdb->dbh), $sql);
            }
        } finally {
            $wpdb->set_charset($wpdb->dbh, $before['charset'], $before['collation']);
        }
    }

    #[Test]
    public function scalarLiteralsReachTheDatabaseWithTheirType(): void
    {
        self::assertSame(
            ['i' => '-7', 'f' => '0.1', 'e' => '1e25', 't' => '1', 'b' => '0', 'n' => null, 's' => "it's"],
            $this->adapter->fetch('SELECT ? AS i, ? AS f, ? AS e, ? AS t, ? AS b, ? AS n, ? AS s', [-7, 0.1, 1.0e25, true, false, null, "it's"]),
        );
        self::assertSame(['v' => '6', 'w' => '4'], $this->adapter->fetch('SELECT 5--? AS v, 5--? AS w', [1, -1]));
        self::assertSame(['v' => '6'], $this->adapter->fetch('SELECT 5--:a AS v', ['a' => 1]));
    }

    /**
     * The server reads `-9223372036854775808` as a unary minus on a number
     * past the signed range; the bound `PHP_INT_MIN` is still a BIGINT with
     * its value.
     */
    #[Test]
    public function theSmallestIntIsBoundAsABigint(): void
    {
        $probe = $this->adapter->dialect()->table('middaglib_it_int_min');
        $this->adapter->execute(sprintf('DROP TABLE IF EXISTS %s', $probe));

        try {
            $this->adapter->execute(sprintf('CREATE TABLE %s AS SELECT ? AS v', $probe), [PHP_INT_MIN]);
            $column = $this->adapter->fetch(sprintf("SELECT DATA_TYPE AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '%s' AND COLUMN_NAME = 'v'", $probe));

            self::assertSame(['t' => 'bigint'], $column);
            self::assertSame(['v' => (string) PHP_INT_MIN], $this->adapter->fetch(sprintf('SELECT v FROM %s', $probe)));
            self::assertSame(['v' => '1'], $this->adapter->fetch('SELECT ? = CAST(? AS SIGNED) AS v', [PHP_INT_MIN, (string) PHP_INT_MIN]));
        } finally {
            $this->adapter->execute(sprintf('DROP TABLE IF EXISTS %s', $probe));
        }
    }

    /**
     * A reserved word is a column of the record helpers: `find()` and
     * `findAll()` quote it through the dialect, and `$wpdb` quotes it in
     * `insert()`, `update()` and `delete()`.
     */
    #[Test]
    public function aReservedWordIsAColumnOfTheRecordHelpers(): void
    {
        $reserved = $this->adapter->dialect()->table('middaglib_it_reserved');
        $this->adapter->execute(sprintf('DROP TABLE IF EXISTS %s', $reserved));
        $this->adapter->execute(sprintf('CREATE TABLE %s (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, `order` INT NOT NULL, `group` VARCHAR(32) NOT NULL, `key` VARCHAR(32) NULL, PRIMARY KEY (id)) ENGINE=InnoDB', $reserved));

        try {
            $id = $this->adapter->insert('middaglib_it_reserved', ['order' => 1, 'group' => 'g', 'key' => 'k']);
            $this->adapter->insert('middaglib_it_reserved', ['order' => 2, 'group' => 'g', 'key' => null]);
            $this->adapter->update('middaglib_it_reserved', ['id' => $id, 'order' => 3]);

            self::assertSame((string) $id, $this->adapter->find('middaglib_it_reserved', ['order' => 3, 'group' => 'g', 'key' => 'k'])['id'] ?? null);
            self::assertCount(1, $this->adapter->findAll('middaglib_it_reserved', ['group' => 'g', 'key' => null]));

            $this->adapter->delete('middaglib_it_reserved', ['order' => 3, 'key' => 'k']);
            self::assertSame([['order' => '2']], $this->adapter->fetchAll(sprintf('SELECT `order` FROM %s', $reserved)));
        } finally {
            $this->adapter->execute(sprintf('DROP TABLE IF EXISTS %s', $reserved));
        }
    }

    #[Test]
    public function anExecutableCommentIsRefusedBeforeTheDatabaseIsCalled(): void
    {
        $this->expectException(WordPressDatabaseException::class);
        $this->expectExceptionMessage('executable comment');

        $this->adapter->fetchAll(sprintf('SELECT code FROM %s WHERE label = ? /*! AND code = ? */', $this->table), ['Alpha', 'a']);
    }

    #[Test]
    public function inClauseAndLimitOffsetExecute(): void
    {
        $this->seed();
        $dialect = $this->adapter->dialect();

        [$in, $params] = $dialect->inClause(['a', 'c']);
        $rows = $this->adapter->fetchAll(
            sprintf('SELECT code FROM %s WHERE code %s ORDER BY code', $this->table, $in),
            $params,
        );
        self::assertSame([['code' => 'a'], ['code' => 'c']], $rows);

        [$emptyIn, $emptyParams] = $dialect->inClause([]);
        self::assertSame([], $this->adapter->fetchAll(
            sprintf('SELECT code FROM %s WHERE code %s', $this->table, $emptyIn),
            $emptyParams,
        ));

        $page = $this->adapter->fetchAll(
            sprintf('SELECT code FROM %s ORDER BY code%s', $this->table, $dialect->limitOffset(1, 1)),
        );
        self::assertSame([['code' => 'b']], $page);

        $tail = $this->adapter->fetchAll(
            sprintf('SELECT code FROM %s ORDER BY code%s', $this->table, $dialect->limitOffset(null, 2)),
        );
        self::assertSame([['code' => 'c']], $tail);

        self::assertSame(
            ['a', 'b', 'c'],
            array_column(iterator_to_array($this->adapter->cursor(sprintf('SELECT code FROM %s ORDER BY code', $this->table)), false), 'code'),
        );
    }

    #[Test]
    public function upsertClauseUpdatesTheExistingRow(): void
    {
        $this->seed();
        $dialect = $this->adapter->dialect();

        $affected = $this->adapter->execute(
            sprintf('INSERT INTO %s (code, label, quantity) VALUES (:code, :label, :quantity)', $this->table)
            . $dialect->upsertClause(['code'], ['label', 'quantity']),
            ['code' => 'a', 'label' => 'Alpha 2', 'quantity' => 10],
        );
        self::assertSame(2, $affected, 'MySQL reports 2 affected rows when ON DUPLICATE KEY UPDATE changes a row.');

        $this->adapter->execute(
            sprintf('INSERT INTO %s (code, label, quantity) VALUES (:code, :label, :quantity)', $this->table)
            . $dialect->upsertClause(['code'], []),
            ['code' => 'b', 'label' => 'ignored', 'quantity' => 99],
        );

        self::assertSame(
            [['code' => 'a', 'label' => 'Alpha 2', 'quantity' => '10'], ['code' => 'b', 'label' => 'Beta', 'quantity' => '2']],
            $this->adapter->fetchAll(sprintf('SELECT code, label, quantity FROM %s WHERE code IN (?, ?) ORDER BY code', $this->table), ['a', 'b']),
        );
    }

    #[Test]
    public function transactionCommitsAndRollsBackWithLockClauses(): void
    {
        $dialect = $this->adapter->dialect();

        $id = $this->adapter->transaction(function (WpdbConnectionAdapter $connection) use ($dialect): int {
            $id = $connection->insert(self::LOGICAL, ['code' => 'tx', 'label' => 'Committed']);
            $locked = $connection->fetch(
                sprintf('SELECT label FROM %s WHERE id = :id%s', $this->table, $dialect->lockClause('update')),
                ['id' => $id],
            );
            self::assertSame(['label' => 'Committed'], $locked);

            $shared = $connection->fetch(
                sprintf('SELECT label FROM %s WHERE id = :id%s', $this->table, $dialect->lockClause('share')),
                ['id' => $id],
            );
            self::assertSame(['label' => 'Committed'], $shared);

            return $id;
        });
        self::assertNotNull($this->adapter->find(self::LOGICAL, ['id' => $id]));

        try {
            $this->adapter->transaction(function (WpdbConnectionAdapter $connection): never {
                $connection->insert(self::LOGICAL, ['code' => 'rolled', 'label' => 'Rolled back']);

                throw new RuntimeException('abort');
            });
            self::fail('The transaction should rethrow.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('abort', $runtimeException->getMessage());
        }

        self::assertNull($this->adapter->find(self::LOGICAL, ['code' => 'rolled']));
    }

    #[Test]
    public function namedParametersAreBoundByNameWhateverTheArrayOrder(): void
    {
        $this->seed();

        $row = $this->adapter->fetch(
            sprintf('SELECT code FROM %s WHERE quantity = :quantity AND label = :label', $this->table),
            ['label' => 'Beta', 'quantity' => 2],
        );

        self::assertSame(['code' => 'b'], $row);
    }

    #[Test]
    public function aNameThatPrefixesAnotherIsNotConfused(): void
    {
        $this->seed();

        $row = $this->adapter->fetch(
            sprintf('SELECT code FROM %s WHERE quantity >= :min AND quantity <= :minimum', $this->table),
            ['minimum' => 2, 'min' => 2],
        );

        self::assertSame(['code' => 'b'], $row);
    }

    #[Test]
    public function inClauseCombinesWithANamedParameter(): void
    {
        $this->seed();
        [$in, $params] = $this->adapter->dialect()->inClause(['a', 'b', 'c']);

        $rows = $this->adapter->fetchAll(
            sprintf('SELECT code FROM %s WHERE quantity > :floor AND code %s ORDER BY code', $this->table, $in),
            ['floor' => 1, ...$params],
        );

        self::assertSame([['code' => 'b'], ['code' => 'c']], $rows);
    }

    #[Test]
    public function anInvalidSelectThroughFetchRaisesTheAdapterException(): void
    {
        $GLOBALS['wpdb']->suppress_errors(true);

        try {
            $this->expectException(WordPressDatabaseException::class);
            $this->adapter->fetch(sprintf('SELECT missing_column FROM %s', $this->table));
        } finally {
            $GLOBALS['wpdb']->suppress_errors(false);
        }
    }

    #[Test]
    public function aFailingNestedTransactionLeavesNothingOfTheOuterOne(): void
    {
        try {
            $this->adapter->transaction(function (WpdbConnectionAdapter $connection): void {
                $connection->insert(self::LOGICAL, ['code' => 'outer', 'label' => 'Outer']);

                try {
                    $connection->transaction(function (WpdbConnectionAdapter $inner): never {
                        $inner->insert(self::LOGICAL, ['code' => 'inner', 'label' => 'Inner']);

                        throw new RuntimeException('abort inner');
                    });
                } catch (RuntimeException) {
                }
            });
            self::fail('The inner failure did not end the outer transaction.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('abort inner', $runtimeException->getMessage());
        }

        self::assertNull($this->adapter->find(self::LOGICAL, ['code' => 'outer']));
        self::assertNull($this->adapter->find(self::LOGICAL, ['code' => 'inner']));
    }

    #[Test]
    public function aFailingQueryRaisesTheAdapterException(): void
    {
        $GLOBALS['wpdb']->suppress_errors(true);

        try {
            $this->expectException(WordPressDatabaseException::class);
            $this->adapter->execute(sprintf('SELECT missing_column FROM %s', $this->table));
        } finally {
            $GLOBALS['wpdb']->suppress_errors(false);
        }
    }

    /**
     * Run `$work` with `$mode` added to the session `sql_mode`, then restore it.
     */
    private function withSqlMode(string $mode, callable $work): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $previous = (string) $wpdb->get_var('SELECT @@SESSION.sql_mode');

        if ($mode !== '') {
            $this->adapter->execute(sprintf("SET SESSION sql_mode = CONCAT_WS(',', @@SESSION.sql_mode, '%s')", $mode));
        }

        try {
            foreach (array_filter(explode(',', $mode)) as $flag) {
                self::assertContains($flag, explode(',', (string) $wpdb->get_var('SELECT @@SESSION.sql_mode')));
            }

            $work();
        } finally {
            $this->adapter->execute(sprintf("SET SESSION sql_mode = '%s'", $previous));
        }
    }

    private function seed(): void
    {
        foreach ([['a', 'Alpha', 1], ['b', 'Beta', 2], ['c', 'Gamma', 3]] as [$code, $label, $quantity]) {
            $this->adapter->insert(self::LOGICAL, ['code' => $code, 'label' => $label, 'quantity' => $quantity]);
        }
    }
}
