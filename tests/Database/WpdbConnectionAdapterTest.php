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

use Middag\Framework\Database\Enum\Capability;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpdbSqlDialect;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Exception\WordPressDatabaseException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use wpdb;

/**
 * @internal
 */
final class WpdbConnectionAdapterTest extends TestCase
{
    private wpdb $wpdb;

    private WpdbConnectionAdapter $adapter;

    protected function setUp(): void
    {
        $this->wpdb = new wpdb();
        $this->adapter = new WpdbConnectionAdapter($this->wpdb, new WpTableNames($this->wpdb, ''));
    }

    #[Test]
    public function supportsReportsTheMysqlCapabilityMatrix(): void
    {
        self::assertTrue($this->adapter->supports(Capability::Transactions));
        self::assertTrue($this->adapter->supports(Capability::JsonWhere));
        self::assertTrue($this->adapter->supports(Capability::Upsert));
        self::assertTrue($this->adapter->supports(Capability::RowLock));
        self::assertTrue($this->adapter->supports(Capability::UpdateLimit));
        self::assertFalse($this->adapter->supports(Capability::Streaming));
        self::assertFalse($this->adapter->supports(Capability::Returning));
        self::assertFalse($this->adapter->supports(Capability::SchemaDiff));
    }

    #[Test]
    public function supportsAnswersFalseForACapabilityTheAdapterDoesNotKnow(): void
    {
        // The capability enum is open: a case added to the framework after
        // this adapter was written must read as "not supported" instead of
        // throwing UnhandledMatchError. PHP cannot build an enum case that
        // does not exist, so the unknown value is proven on the match itself:
        // it must end in a `default => false` arm.
        foreach (Capability::cases() as $capability) {
            $this->adapter->supports($capability);
        }

        $method = new ReflectionMethod(WpdbConnectionAdapter::class, 'supports');
        $file = (string) $method->getFileName();
        $lines = array_slice(
            (array) file($file),
            (int) $method->getStartLine() - 1,
            (int) $method->getEndLine() - (int) $method->getStartLine() + 1,
        );
        $body = implode('', array_map(strval(...), $lines));

        self::assertMatchesRegularExpression('/\bdefault\s*=>\s*false\s*,?\s*\};/', $body);
    }

    #[Test]
    public function defaultDialectIsBuiltFromTheWpdbPrefix(): void
    {
        $dialect = $this->adapter->dialect();

        self::assertInstanceOf(WpdbSqlDialect::class, $dialect);
        self::assertSame('wp_items', $dialect->table('items'));
    }

    #[Test]
    public function anInjectedDialectIsReturnedAsIs(): void
    {
        $custom = new WpdbSqlDialect(new WpTableNames($this->wpdb, 'acme_'));
        $adapter = new WpdbConnectionAdapter($this->wpdb, new WpTableNames($this->wpdb, ''), $custom);

        self::assertSame($custom, $adapter->dialect());
    }

    #[Test]
    public function executeInlinesNamedParamsAsLiteralsWithoutPrepare(): void
    {
        $this->adapter->execute('UPDATE wp_t SET a = :a WHERE id = :id', ['a' => 'x', 'id' => 7]);

        self::assertSame(['query'], array_column($this->wpdb->calls, 'method'));
        self::assertSame(["UPDATE wp_t SET a = 'x' WHERE id = 7"], $this->wpdb->sent);
    }

    #[Test]
    public function executeFailureThrowsWithTheWpdbError(): void
    {
        $failing = new class extends wpdb {
            public function query(string $query): bool|int
            {
                if ($this->answers($query, $answer)) {
                    return $answer;
                }

                $this->last_error = 'syntax error';

                return false;
            }
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('wpdb query failed.');

        (new WpdbConnectionAdapter($failing, new WpTableNames($failing, '')))->execute('UPDATE wp_t SET a = 1');
    }

    #[Test]
    public function ddlReportedAsTrueByWpdbIsZeroAffectedRows(): void
    {
        // wpdb::query() returns true for CREATE, ALTER, TRUNCATE and DROP;
        // (int) true would read as one affected row.
        $ddl = new class extends wpdb {
            public function query(string $query): bool|int
            {
                if ($this->answers($query, $answer)) {
                    return $answer;
                }

                return true;
            }
        };

        self::assertSame(0, (new WpdbConnectionAdapter($ddl, new WpTableNames($ddl, '')))->execute('CREATE TABLE wp_t (id INT)'));
    }

    #[Test]
    public function withoutAMysqliConnectionTheCountWpdbReturnsIsReturned(): void
    {
        $dml = new class extends wpdb {
            public function query(string $query): bool|int
            {
                if ($this->answers($query, $answer)) {
                    return $answer;
                }

                return 3;
            }
        };

        self::assertSame(3, (new WpdbConnectionAdapter($dml, new WpTableNames($dml, '')))->execute('UPDATE wp_t SET a = 1'));
    }

    /**
     * wpdb tells DDL by a keyword at the start followed by whitespace, so a
     * DDL statement that starts with a comment, or has a comment right after
     * its keyword, comes back as a number (the rows read, 0); the connection
     * then holds the rows a copy counted. The first keyword after whitespace
     * and comments decides: DDL is 0 whatever the count.
     */
    #[Test]
    #[DataProvider('ddlThatWpdbDoesNotRecognise')]
    public function ddlThatWpdbAnswersWithACountIsZeroAffectedRows(string $sql): void
    {
        $counting = new class extends wpdb {
            public function query(string $query): bool|int
            {
                if ($this->answers($query, $answer)) {
                    return $answer;
                }

                return 3;
            }
        };

        self::assertSame(0, (new WpdbConnectionAdapter($counting, new WpTableNames($counting, '')))->execute($sql));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ddlThatWpdbDoesNotRecognise(): iterable
    {
        yield 'block comment before CREATE ... SELECT' => ['/* m */ CREATE TABLE wp_x SELECT * FROM wp_t'];

        yield 'dash comment before a copying ALTER' => ["-- x\nALTER TABLE wp_t MODIFY a INT, ALGORITHM=COPY"];

        yield 'hash comment before DROP' => ["# x\nDROP TABLE wp_t"];

        yield 'comment after the keyword' => ['ALTER/**/TABLE wp_t MODIFY a INT, ALGORITHM=COPY'];

        yield 'comments and newlines before TRUNCATE' => ["\n/* a */\n/* b */\tTRUNCATE TABLE wp_t"];

        yield 'RENAME' => ['RENAME TABLE wp_t TO wp_u'];

        yield 'lower case after a comment' => ['/**/create table wp_x select 1 as a'];

        yield 'executable comment around CREATE' => ['/*!50000 CREATE TABLE wp_x SELECT * FROM wp_t */'];

        yield 'MariaDB executable comment' => ['/*M!100000 ALTER TABLE wp_t FORCE */'];

        yield 'byte above 0x7F as whitespace' => ["\xA0ALTER\xA0TABLE wp_t FORCE"];

        // Accepted limit: the marker counts whatever its version, so DDL
        // inside a comment a server skips still makes the statement DDL.
        yield 'DDL inside a version-gated executable comment' => ['/*!99999 DROP TABLE wp_t */ UPDATE wp_t SET a = 1'];

        yield 'DDL inside a MariaDB executable comment' => ['/*M!100000 DROP TABLE wp_t */ UPDATE wp_t SET a = 1'];

        yield 'ALTER after a dash comment opened by 0xA0' => ["--\xA0x\nALTER TABLE wp_t FORCE"];

        yield 'a comment that hides a quote' => ["/* it's */ CREATE TABLE wp_x SELECT * FROM wp_t"];
    }

    /**
     * Only the first keyword decides: a DML statement or a read keeps the
     * count, whatever words come after it or stand in a comment or a
     * literal before it.
     */
    #[Test]
    #[DataProvider('notDdl')]
    public function aStatementThatIsNotDdlKeepsTheCountWpdbReturns(string $sql): void
    {
        $counting = new class extends wpdb {
            public function query(string $query): bool|int
            {
                if ($this->answers($query, $answer)) {
                    return $answer;
                }

                return 3;
            }
        };

        self::assertSame(3, (new WpdbConnectionAdapter($counting, new WpTableNames($counting, '')))->execute($sql));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notDdl(): iterable
    {
        yield 'DML after a comment that names DDL' => ['/* DROP TABLE */ UPDATE wp_t SET a = 1'];

        yield 'DML after a dash comment that names DDL' => ["-- CREATE\nDELETE FROM wp_t"];

        yield 'a keyword that only starts a word' => ['CREATED_AT_FIX(1)'];

        yield 'a dollar after the keyword' => ['DROP$x(1)'];

        yield 'DDL words later in the SQL' => ['INSERT INTO wp_t SELECT 1 FROM dual WHERE 1 = 1 /* ALTER */'];

        yield 'a literal first' => ["'CREATE' UNION SELECT 1"];

        yield 'a backtick identifier first' => ['`DROP` x'];

        yield 'OPTIMIZE' => ['OPTIMIZE TABLE wp_t'];

        yield 'ANALYZE' => ['ANALYZE TABLE wp_t'];

        yield 'REPAIR' => ['REPAIR TABLE wp_t'];

        yield 'a word between the comments and the keyword' => ['/* a */ x CREATE TABLE wp_t'];

        // A dash comment opened by a byte above 0x7F is kept by the walker
        // when no params are given; latin1 reads 0xA0 as the space that
        // opens it, so the words in it are no keyword.
        yield 'DML after a dash comment opened by 0xA0 that names DDL' => ["--\xA0DROP TABLE x\nUPDATE wp_t SET a = 1"];

        yield 'DELETE after a dash comment opened by 0xA0 with a DDL word' => ["--\xA0 note: drop old rows\nDELETE FROM wp_t WHERE a < 1"];
    }

    /**
     * A drop-in may keep a mysqli object that never connected or was closed;
     * PHP throws an Error on any read of it. The count is then the one
     * query() returned, and the charset check judges the property alone.
     */
    #[Test]
    public function aMysqliConnectionThatIsNotOpenFallsBackToWhatWpdbReports(): void
    {
        $dropIn = new class extends wpdb {
            /** @var list<string> */
            public array $sent = [];

            public mixed $dbh;

            public function __construct()
            {
                $this->dbh = mysqli_init();
            }

            public function query(string $query): bool|int
            {
                if ($this->answers($query, $answer)) {
                    return $answer;
                }

                $this->sent[] = $query;

                return 3;
            }

            public function get_row(?string $query = null, string $output = 'OBJECT', int $y = 0): mixed
            {
                $this->sent[] = (string) $query;

                return ['a' => '1'];
            }
        };
        $adapter = new WpdbConnectionAdapter($dropIn, new WpTableNames($dropIn, ''));

        self::assertSame(3, $adapter->execute('UPDATE wp_t SET a = ?', [1]));
        self::assertSame(['a' => '1'], $adapter->fetch('SELECT ? AS a', [1]));
        self::assertSame(['UPDATE wp_t SET a = 1', 'SELECT 1 AS a'], $dropIn->sent);

        $dropIn->charset = 'gbk';
        $this->expectException(WordPressDatabaseException::class);
        $adapter->fetch("SELECT ? AS `caf\u{e9}`", [1]);
    }

    #[Test]
    public function aNamedParamWithNoMatchingTokenLeavesTheSqlUnchanged(): void
    {
        // ":id" has no matching token in the SQL — replaceFirst() returns the
        // haystack unchanged instead of injecting a placeholder for it.
        $this->adapter->execute('UPDATE wp_t SET a = :a', ['a' => 'x', 'id' => 7]);

        self::assertSame(["UPDATE wp_t SET a = 'x'"], $this->wpdb->sent);
    }

    #[Test]
    public function namedParamsAreBoundInPlaceholderOrderNotArrayOrder(): void
    {
        $this->adapter->fetchAll('SELECT * FROM wp_t WHERE b = :b AND a = :a', ['a' => 1, 'b' => 'two']);

        self::assertSame(["SELECT * FROM wp_t WHERE b = 'two' AND a = 1"], $this->wpdb->sent);
    }

    #[Test]
    public function aNamedParamDoesNotMatchALongerName(): void
    {
        $this->adapter->fetchAll('SELECT * FROM wp_t WHERE a = :idx AND b = :id', ['id' => 1, 'idx' => 2]);

        self::assertSame(['SELECT * FROM wp_t WHERE a = 2 AND b = 1'], $this->wpdb->sent);
    }

    #[Test]
    public function aRepeatedNamedParamIsBoundOncePerOccurrence(): void
    {
        $this->adapter->fetchAll('SELECT * FROM wp_t WHERE a = :v OR b = :v', ['v' => 'x']);

        self::assertSame(["SELECT * FROM wp_t WHERE a = 'x' OR b = 'x'"], $this->wpdb->sent);
    }

    #[Test]
    public function inClauseParamsCombineWithOtherNamedParams(): void
    {
        [$in, $params] = $this->adapter->dialect()->inClause(range(1, 11));

        $this->adapter->fetchAll(sprintf('SELECT * FROM wp_t WHERE s = :s AND id %s', $in), ['s' => 'x', ...$params]);

        self::assertSame(["SELECT * FROM wp_t WHERE s = 'x' AND id IN (" . implode(',', range(1, 11)) . ')'], $this->wpdb->sent);
    }

    #[Test]
    public function placeholdersInsideQuotedStringsAreLeftAlone(): void
    {
        $this->adapter->fetchAll("SELECT * FROM wp_t WHERE a = '12:30 ?' AND b = :b", ['b' => 1]);

        self::assertSame(["SELECT * FROM wp_t WHERE a = '12:30 ?' AND b = 1"], $this->wpdb->sent);
    }

    /**
     * @param array<int|string, mixed> $params
     */
    #[Test]
    #[DataProvider('percentInAQuotedIdentifier')]
    public function aPercentInAQuotedIdentifierReachesTheDatabaseAsWrittenAndTheValueStaysQuoted(string $name, string $template, array $params): void
    {
        $identifier = (new WpdbSqlDialect(new WpTableNames($this->wpdb, '')))->quoteIdentifier($name);

        $this->adapter->fetchAll(sprintf($template, $identifier), $params);

        self::assertSame(['get_results'], array_column($this->wpdb->calls, 'method'));
        self::assertSame([sprintf("SELECT * FROM wp_t WHERE `%s` = '` OR 1=1 OR `x'", $name)], $this->wpdb->sent);
    }

    /**
     * @return iterable<string, array{string, string, array<int|string, mixed>}>
     */
    public static function percentInAQuotedIdentifier(): iterable
    {
        $value = '` OR 1=1 OR `x';

        yield 'numbered placeholder, named' => ['a%1$s', 'SELECT * FROM wp_t WHERE %s = :v', ['v' => $value]];

        yield 'numbered placeholder, positional' => ['a%1$s', 'SELECT * FROM wp_t WHERE %s = ?', [$value]];

        yield 'escaped percent, named' => ['a%%', 'SELECT * FROM wp_t WHERE %s = :v', ['v' => $value]];

        yield 'escaped percent, positional' => ['a%%', 'SELECT * FROM wp_t WHERE %s = ?', [$value]];
    }

    #[Test]
    public function aPercentInALiteralOrInBareSqlIsNotReadAsAPlaceholder(): void
    {
        $this->adapter->fetchAll("SELECT * FROM wp_t WHERE a LIKE '50%s%%' AND \"b%d\" = 1 AND id % 2 = :v", ['v' => 'x']);

        self::assertSame(
            ["SELECT * FROM wp_t WHERE a LIKE '50%s%%' AND \"b%d\" = 1 AND id % 2 = 'x'"],
            $this->wpdb->sent,
        );
    }

    #[Test]
    public function withoutParamsTheSqlIsSentAsGiven(): void
    {
        $this->adapter->fetchAll('SELECT * FROM wp_t WHERE `a%1$s` = 1 AND `b%%` = 2');

        self::assertCount(1, $this->wpdb->calls);
        self::assertSame('get_results', $this->wpdb->calls[0]['method']);
        self::assertSame('SELECT * FROM wp_t WHERE `a%1$s` = 1 AND `b%%` = 2', $this->wpdb->calls[0]['args'][0]);
    }

    #[Test]
    public function aNamedPlaceholderWithoutAValueIsRejected(): void
    {
        $this->expectException(WordPressDatabaseException::class);
        $this->expectExceptionMessage(':missing');

        $this->adapter->fetchAll('SELECT * FROM wp_t WHERE a = :a AND b = :missing', ['a' => 1]);
    }

    #[Test]
    public function fetchThrowsWhenWpdbReportsAnError(): void
    {
        $failing = new class extends wpdb {
            public function get_row(?string $query = null, string $output = 'OBJECT', int $y = 0): ?array
            {
                $this->last_error = 'Unknown column';

                return null;
            }
        };

        $this->expectException(WordPressDatabaseException::class);
        $this->expectExceptionMessage('wpdb query failed.');

        (new WpdbConnectionAdapter($failing, new WpTableNames($failing, '')))->fetch('SELECT nope FROM wp_t');
    }

    #[Test]
    public function fetchAllThrowsWhenWpdbReportsAnError(): void
    {
        $failing = new class extends wpdb {
            public function get_results(?string $query = null, string $output = 'OBJECT'): ?array
            {
                $this->last_error = 'Unknown column';

                return null;
            }
        };

        $this->expectException(WordPressDatabaseException::class);

        (new WpdbConnectionAdapter($failing, new WpTableNames($failing, '')))->fetchAll('SELECT nope FROM wp_t');
    }

    #[Test]
    public function aNestedTransactionRunsInASavepoint(): void
    {
        $this->adapter->transaction(function (WpdbConnectionAdapter $connection): void {
            $connection->transaction(static fn (): null => null);
        });

        self::assertSame(
            [['START TRANSACTION'], ['SAVEPOINT wp_adapter_sp_0'], ['SAVEPOINT wp_adapter_sp_1'], ['RELEASE SAVEPOINT wp_adapter_sp_1'], ['RELEASE SAVEPOINT wp_adapter_sp_0'], ['COMMIT']],
            array_column($this->wpdb->calls, 'args'),
        );
    }

    #[Test]
    public function aFailingNestedTransactionEndsTheOuterOneAlsoWhenCaught(): void
    {
        $failure = new RuntimeException('inner');
        $thrown = null;

        try {
            $this->adapter->transaction(static function (WpdbConnectionAdapter $connection) use ($failure): void {
                try {
                    $connection->transaction(static function () use ($failure): never {
                        throw $failure;
                    });
                } catch (RuntimeException) {
                }
            });
        } catch (RuntimeException $runtimeException) {
            $thrown = $runtimeException;
        }

        self::assertSame($failure, $thrown);

        self::assertSame(
            [['START TRANSACTION'], ['SAVEPOINT wp_adapter_sp_0'], ['SAVEPOINT wp_adapter_sp_1'], ['ROLLBACK TO SAVEPOINT wp_adapter_sp_1'], ['ROLLBACK TO SAVEPOINT wp_adapter_sp_0'], ['ROLLBACK']],
            array_column($this->wpdb->calls, 'args'),
        );
    }

    #[Test]
    public function theOutermostBoundaryHoldsASavepointItReleasesBeforeTheCommit(): void
    {
        $this->adapter->transaction(static fn (): null => null);

        self::assertSame(
            [['START TRANSACTION'], ['SAVEPOINT wp_adapter_sp_0'], ['RELEASE SAVEPOINT wp_adapter_sp_0'], ['COMMIT']],
            array_column($this->wpdb->calls, 'args'),
        );
    }

    #[Test]
    public function aTransactionEndedByTheServerWithNoNestedBoundaryIsNeverReportedAsCommitted(): void
    {
        // A deadlock or DDL sent straight through $wpdb, whose error wpdb
        // swallows, leaves no exception in the work; the outermost
        // boundary's own savepoint is gone, so its release fails.
        $ended = new class extends wpdb {
            public function query(string $query): bool|int
            {
                if ($this->answers($query, $answer)) {
                    return $answer;
                }

                parent::query($query);
                $this->last_error = $query === 'RELEASE SAVEPOINT wp_adapter_sp_0' ? 'SAVEPOINT wp_adapter_sp_0 does not exist' : '';

                return $this->last_error === '' ? 1 : false;
            }
        };
        $adapter = new WpdbConnectionAdapter($ended, new WpTableNames($ended, ''));

        try {
            $adapter->transaction(static fn (): string => 'done');
            self::fail('The boundary reported a commit the server never made.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('ended by the server', $wordPressDatabaseException->getMessage());
            self::assertStringContainsString('may be committed', $wordPressDatabaseException->getMessage());
            self::assertSame('The database refused it.', $wordPressDatabaseException->getPrevious()?->getPrevious()?->getMessage());
        }

        self::assertSame(0, $adapter->transactionDepth());
        self::assertSame(
            [['START TRANSACTION'], ['SAVEPOINT wp_adapter_sp_0'], ['RELEASE SAVEPOINT wp_adapter_sp_0'], ['ROLLBACK']],
            array_column($ended->calls, 'args'),
        );
    }

    #[Test]
    public function aTransactionEndedByTheServerFailsTheNestedAndTheOuterBoundary(): void
    {
        // A deadlock or a DDL statement ends the transaction: the savepoint
        // is gone, so its rollback fails and the outer one cannot commit.
        $ended = new class extends wpdb {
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
        $adapter = new WpdbConnectionAdapter($ended, new WpTableNames($ended, ''));
        $inner = null;

        try {
            $adapter->transaction(static function (WpdbConnectionAdapter $connection) use (&$inner): void {
                try {
                    $connection->transaction(static function (): never {
                        throw new RuntimeException('deadlock');
                    });
                } catch (WordPressDatabaseException $wordPressDatabaseException) {
                    $inner = $wordPressDatabaseException;
                }

                try {
                    $connection->transaction(static fn (): null => null);
                    self::fail('A nested boundary opened in a transaction the server ended.');
                } catch (WordPressDatabaseException) {
                    // No SAVEPOINT is sent: it would run outside any transaction.
                }
            });
            self::fail('The outer boundary committed a transaction the server ended.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('ended by the server', $wordPressDatabaseException->getMessage());
        }

        self::assertInstanceOf(WordPressDatabaseException::class, $inner);
        self::assertSame('The database refused it.', $inner->getPrevious()?->getMessage());
        self::assertSame('deadlock', $inner->getPrevious()?->getPrevious()?->getMessage());
        self::assertSame(0, $adapter->transactionDepth());
        // The failed ROLLBACK TO escalates to a full ROLLBACK at once; the
        // outermost boundary rolls back again when it ends.
        self::assertSame(
            [['START TRANSACTION'], ['SAVEPOINT wp_adapter_sp_0'], ['SAVEPOINT wp_adapter_sp_1'], ['ROLLBACK TO SAVEPOINT wp_adapter_sp_1'], ['ROLLBACK'], ['ROLLBACK']],
            array_column($ended->calls, 'args'),
        );
    }

    #[Test]
    public function fetchRewritesPositionalParamsAndReturnsTheRow(): void
    {
        $this->wpdb->mock_row = ['id' => '5', 'title' => 'hello'];

        $row = $this->adapter->fetch('SELECT * FROM wp_t WHERE id = ? AND score > ?', [5, 1.5]);

        self::assertSame(['id' => '5', 'title' => 'hello'], $row);
        self::assertSame(['SELECT * FROM wp_t WHERE id = 5 AND score > 1.5E+0'], $this->wpdb->sent);
    }

    #[Test]
    public function fetchReturnsNullWhenNoRowMatches(): void
    {
        $this->wpdb->mock_row = null;

        self::assertNull($this->adapter->fetch('SELECT * FROM wp_t WHERE id = ?', [99]));
    }

    #[Test]
    public function fetchAllReturnsAnEmptyArrayWhenWpdbYieldsNothing(): void
    {
        $this->wpdb->mock_results = null;

        self::assertSame([], $this->adapter->fetchAll('SELECT * FROM wp_t'));
    }

    #[Test]
    public function transactionCommitsAndReturnsTheWorkResult(): void
    {
        $result = $this->adapter->transaction(static fn (): string => 'done');

        self::assertSame('done', $result);
        $statements = array_column($this->wpdb->calls, 'args');
        self::assertSame(['START TRANSACTION'], $statements[0]);
        self::assertSame(['COMMIT'], $statements[array_key_last($statements)]);
    }

    #[Test]
    public function transactionRollsBackAndRethrowsOnFailure(): void
    {
        try {
            $this->adapter->transaction(static function (): never {
                throw new RuntimeException('boom');
            });
            self::fail('expected the work exception to be rethrown');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('boom', $runtimeException->getMessage());
        }

        $statements = array_column($this->wpdb->calls, 'args');
        self::assertSame(['ROLLBACK'], $statements[array_key_last($statements)]);
    }

    #[Test]
    public function insertReturnsTheWpdbInsertId(): void
    {
        $this->wpdb->insert_id = 42;

        $id = $this->adapter->insert('t', ['title' => 'x']);

        self::assertSame(42, $id);
        self::assertSame(['wp_t', ['title' => 'x'], null], $this->wpdb->calls[0]['args']);
    }

    #[Test]
    public function recordWritesApplyTheTablePrefixToALogicalName(): void
    {
        $this->adapter->insert('t', ['title' => 'x']);
        $this->adapter->update('t', ['id' => 1, 'title' => 'y']);
        $this->adapter->delete('t', ['id' => 1]);

        self::assertSame('wp_t', $this->wpdb->calls[0]['args'][0]);
        self::assertSame('wp_t', $this->wpdb->calls[1]['args'][0]);
        self::assertSame('wp_t', $this->wpdb->calls[2]['args'][0]);
    }

    #[Test]
    public function recordReadsApplyTheTablePrefixToALogicalName(): void
    {
        $this->wpdb->mock_row = ['id' => '1'];
        $this->adapter->find('t', ['id' => 1]);
        $this->adapter->findAll('t');

        $sql = implode(' ', array_map(static fn (array $c): string => (string) $c['args'][0], $this->wpdb->calls));
        self::assertStringContainsString('FROM `wp_t`', $sql);
        self::assertStringNotContainsString('FROM `t`', $sql);
    }

    #[Test]
    public function insertFailureThrowsWithTheWpdbError(): void
    {
        $failing = new class extends wpdb {
            public function insert(string $table, array $data, mixed $format = null): false|int
            {
                $this->last_error = 'duplicate entry';

                return false;
            }
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('wpdb insert into [t] failed.');

        (new WpdbConnectionAdapter($failing, new WpTableNames($failing, '')))->insert('t', ['title' => 'x']);
    }

    #[Test]
    public function updateRequiresAnIdElement(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('"id"');

        $this->adapter->update('t', ['title' => 'x']);
    }

    #[Test]
    public function updateFailureThrowsWithTheWpdbError(): void
    {
        $failing = new class extends wpdb {
            public function update(string $table, array $data, array $where, mixed $format = null, mixed $where_format = null): false|int
            {
                $this->last_error = 'lock timeout';

                return false;
            }
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('wpdb update of [t] failed.');

        (new WpdbConnectionAdapter($failing, new WpTableNames($failing, '')))->update('t', ['id' => 7, 'title' => 'x']);
    }

    #[Test]
    public function updateSplitsTheIdIntoTheWhereClause(): void
    {
        $this->adapter->update('t', ['id' => 7, 'title' => 'x']);

        self::assertSame(
            ['wp_t', ['title' => 'x'], ['id' => 7], null, null],
            $this->wpdb->calls[0]['args'],
        );
    }

    #[Test]
    public function deleteFailureThrowsWithTheWpdbError(): void
    {
        $failing = new class extends wpdb {
            public function delete(string $table, array $where, mixed $where_format = null): false|int
            {
                $this->last_error = 'lock timeout';

                return false;
            }
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('wpdb delete from [wp_t] failed.');

        (new WpdbConnectionAdapter($failing, new WpTableNames($failing, '')))->delete('wp_t', ['id' => 1]);
    }

    #[Test]
    public function findCompilesAnEqualityWhereClauseWithLimitOne(): void
    {
        $this->wpdb->mock_row = ['id' => '1'];

        $row = $this->adapter->find('t', ['status' => 'publish', 'author' => 3]);

        self::assertSame(['id' => '1'], $row);
        self::assertSame(['get_row'], array_column($this->wpdb->calls, 'method'));
        self::assertSame(["SELECT * FROM `wp_t` WHERE `status` = 'publish' AND `author` = 3 LIMIT 1"], $this->wpdb->sent);
    }

    /**
     * `= NULL` matches no row, so a null condition is written `IS NULL`, as
     * `$wpdb->delete()` writes it.
     */
    #[Test]
    public function findWritesANullConditionAsIsNull(): void
    {
        $this->adapter->find('t', ['parent' => null, 'status' => 'publish']);
        $this->adapter->findAll('t', ['parent' => null]);

        self::assertSame([
            "SELECT * FROM `wp_t` WHERE `parent` IS NULL AND `status` = 'publish' LIMIT 1",
            'SELECT * FROM `wp_t` WHERE `parent` IS NULL',
        ], $this->wpdb->sent);
    }

    #[Test]
    public function findAllWithoutConditionsSelectsEverything(): void
    {
        $this->wpdb->mock_results = [['id' => '1'], ['id' => '2']];

        $rows = $this->adapter->findAll('t');

        self::assertCount(2, $rows);
        $getResults = $this->wpdb->calls[0];
        self::assertSame('get_results', $getResults['method']);
        self::assertSame('SELECT * FROM `wp_t`', $getResults['args'][0]);
    }

    #[Test]
    public function cursorBuffersAndYieldsEveryRow(): void
    {
        $this->wpdb->mock_results = [['id' => '1'], ['id' => '2']];

        $rows = iterator_to_array($this->adapter->cursor('SELECT * FROM wp_t'));

        self::assertSame([['id' => '1'], ['id' => '2']], $rows);
    }

    #[Test]
    public function transactionDepthCountsNestedCalls(): void
    {
        self::assertSame(0, $this->adapter->transactionDepth());
        $seen = [];

        try {
            $this->adapter->transaction(function () use (&$seen): void {
                $seen[] = $this->adapter->transactionDepth();

                $this->adapter->transaction(function () use (&$seen): void {
                    $seen[] = $this->adapter->transactionDepth();
                });

                try {
                    $this->adapter->transaction(static function (): never {
                        throw new RuntimeException('inner');
                    });
                } catch (RuntimeException) {
                    $seen[] = $this->adapter->transactionDepth();
                }
            });
            self::fail('The inner failure did not end the outer transaction.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('inner', $runtimeException->getMessage());
        }

        self::assertSame([1, 2, 1], $seen);
        self::assertSame(0, $this->adapter->transactionDepth());
        self::assertSame(['START TRANSACTION', 'SAVEPOINT wp_adapter_sp_0', 'SAVEPOINT wp_adapter_sp_1', 'RELEASE SAVEPOINT wp_adapter_sp_1', 'SAVEPOINT wp_adapter_sp_1', 'ROLLBACK TO SAVEPOINT wp_adapter_sp_1', 'ROLLBACK TO SAVEPOINT wp_adapter_sp_0', 'ROLLBACK'], $this->wpdb->sent);
    }
}
