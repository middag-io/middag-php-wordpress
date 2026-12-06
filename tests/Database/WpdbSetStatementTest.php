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
use wpdb;

/**
 * MariaDB's `SET STATEMENT sql_mode=... FOR <stmt>` reports the statement's
 * `NO_BACKSLASH_ESCAPES` in its reply while the session goes back to its own
 * mode, and mysqli escapes the next bound value for the reported one. The
 * adapter refuses `SET STATEMENT` where the server reads it as SQL, with or
 * without params, before `$wpdb` is asked for anything; inside a literal or a
 * comment the words are plain text.
 *
 * @internal
 */
#[CoversClass(WpdbConnectionAdapter::class)]
final class WpdbSetStatementTest extends TestCase
{
    private wpdb $wpdb;

    private WpdbConnectionAdapter $adapter;

    protected function setUp(): void
    {
        $this->wpdb = new wpdb();
        $this->adapter = new WpdbConnectionAdapter($this->wpdb, new WpTableNames($this->wpdb, ''));
    }

    /**
     * @param array<int|string, mixed> $params
     */
    #[Test]
    #[DataProvider('refused')]
    public function setStatementIsRefusedBeforeWpdbIsCalled(string $sql, array $params): void
    {
        foreach (['execute', 'fetch', 'fetchAll'] as $method) {
            try {
                $this->adapter->{$method}($sql, $params);
                self::fail($method . ' must refuse the SQL.');
            } catch (WordPressDatabaseException $wordPressDatabaseException) {
                self::assertStringContainsString('SET STATEMENT is refused', $wordPressDatabaseException->getMessage());
            }
        }

        self::assertSame([], $this->wpdb->calls);
        self::assertSame([], $this->wpdb->escaped);
    }

    /**
     * @return iterable<string, array{string, array<int|string, mixed>}>
     */
    public static function refused(): iterable
    {
        yield 'no params, off' => ["SET STATEMENT sql_mode='' FOR UPDATE wp_options SET autoload = 'no' WHERE option_id = 1", []];

        yield 'no params, on' => ["SET STATEMENT sql_mode='NO_BACKSLASH_ESCAPES' FOR SELECT 1", []];

        yield 'positional' => ["SET STATEMENT sql_mode='' FOR UPDATE wp_options SET autoload = ? WHERE option_id = 1", ['no']];

        yield 'named' => ["SET STATEMENT sql_mode='' FOR SELECT :v", ['v' => 'x']];

        yield 'lower case' => ["set statement sql_mode='' for select 1", []];

        yield 'mixed case' => ['Set Statement max_statement_time=1 FOR SELECT 1', []];

        yield 'tab and newline' => ["SET\t\n STATEMENT sql_mode='' FOR SELECT 1", []];

        yield 'leading space and comment' => ["  /* note */ SET STATEMENT sql_mode='' FOR SELECT 1", []];

        yield 'comment between the words' => ["SET/**/STATEMENT sql_mode='' FOR SELECT 1", []];

        yield 'hash comment between the words' => ["SET # x\nSTATEMENT sql_mode='' FOR SELECT 1", []];

        yield 'dash comment between the words' => ["SET -- x\nSTATEMENT sql_mode='' FOR SELECT 1", []];

        yield 'executable comment between the words, no params' => ["SET/*!STATEMENT*/ sql_mode='' FOR SELECT 1", []];

        yield 'empty executable comment between the words, no params' => ["SET/*!*/STATEMENT sql_mode='' FOR SELECT 1", []];

        yield 'NBSP between the words (latin1 whitespace)' => ["SET\xA0STATEMENT sql_mode='' FOR SELECT 1", []];

        yield 'NBSP between the words, with params' => ["SET\xA0STATEMENT sql_mode='' FOR SELECT ?", ['x']];

        yield 'dash comment opened by NBSP (latin1), no params' => ["SET--\xA0x\nSTATEMENT sql_mode='' FOR SELECT 1", []];

        yield 'executable comment, no params' => ["/*!100000 SET STATEMENT sql_mode='' FOR */ SELECT 1", []];

        yield 'MariaDB executable comment, no params' => ["/*M! SET STATEMENT sql_mode='' FOR */ SELECT 1", []];

        yield 'after a statement separator' => ["SELECT 1; SET STATEMENT sql_mode='' FOR SELECT 1", []];

        yield 'after a literal' => ["SELECT 'a'; SET STATEMENT sql_mode='' FOR SELECT ?", ['x']];

        yield 'backslash run read by the mode, no params' => ["SELECT 'x\\'' SET STATEMENT sql_mode='' FOR SELECT 1 '", []];

        // The walker ends the run at the second quote; with backslash escapes
        // the server ends it at the third, and reads the words as SQL.
        yield 'backslash run, the words in the next run, no params' => ["SELECT 'x\\' ' SET STATEMENT sql_mode='' FOR SELECT 1 '", []];

        yield 'backslash run, double quotes, no params' => ['SELECT "x\" " SET STATEMENT sql_mode=0 FOR SELECT 1 "', []];

        yield 'backslash run, a comment after it, no params' => ["SELECT 'x\\' /* ' SET STATEMENT sql_mode=0 FOR SELECT 1 -- */", []];

        // Known false positive, failing closed: the words are matched
        // anywhere outside literals and comments, so a column named
        // statement in an UPDATE's SET is refused.
        yield 'known false positive: a column named statement' => ['UPDATE wp_t SET statement = 1 WHERE id = 1', []];
    }

    /**
     * @param array<int|string, mixed> $params
     */
    #[Test]
    #[DataProvider('allowed')]
    public function theWordsInsideALiteralOrACommentOrAsPartOfAWordAreAllowed(string $sql, array $params): void
    {
        $this->adapter->fetchAll($sql, $params);

        self::assertCount(1, $this->wpdb->calls);
    }

    /**
     * @return iterable<string, array{string, array<int|string, mixed>}>
     */
    public static function allowed(): iterable
    {
        yield 'single-quoted literal' => ["SELECT 'SET STATEMENT x FOR' AS a", []];

        yield 'double-quoted literal' => ['SELECT "SET STATEMENT x FOR" AS a', []];

        yield 'backtick identifier' => ['SELECT 1 AS `SET STATEMENT`', []];

        yield 'block comment' => ['SELECT 1 /* SET STATEMENT */', []];

        yield 'hash comment' => ["SELECT 1 # SET STATEMENT\n", []];

        yield 'dash comment' => ["SELECT 1 -- SET STATEMENT\n", []];

        yield 'literal with params' => ["SELECT 'SET STATEMENT' AS a, ? AS b", ['x']];

        yield 'bound value' => ['SELECT ? AS a', ["SET STATEMENT sql_mode='' FOR SELECT 1"]];

        yield 'part of a word' => ['SELECT 1 AS RESET_STATEMENT, 2 AS SET_STATEMENTS', []];

        yield 'the known false positive with the column in backticks' => ['UPDATE wp_t SET `statement` = 1 WHERE id = 1', []];

        yield 'SET alone' => ["UPDATE wp_options SET option_value = ? WHERE option_name = 'statement'", ['x']];
    }
}
