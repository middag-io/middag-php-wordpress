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
 * A `SET NAMES` or an assignment to a connection charset variable sent as a
 * query changes the charset the server reads without telling mysqli, which
 * keeps escaping every bound value for the old one. The adapter refuses such
 * a statement-level `SET` where the server reads it as SQL, with or without
 * params, before `$wpdb` is asked for anything; the words inside a literal or
 * a comment, a read of the variables and a `SET` clause of an `UPDATE` pass.
 *
 * @internal
 */
#[CoversClass(WpdbConnectionAdapter::class)]
final class WpdbCharsetChangeTest extends TestCase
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
    public function aCharsetChangeIsRefusedBeforeWpdbIsCalled(string $sql, array $params): void
    {
        foreach (['execute', 'fetch', 'fetchAll', 'cursor'] as $method) {
            try {
                $result = $this->adapter->{$method}($sql, $params);

                if (is_iterable($result)) {
                    foreach ($result as $row) {
                        // Drain the generator so the SQL is sent.
                    }
                }

                self::fail($method . ' must refuse the SQL.');
            } catch (WordPressDatabaseException $wordPressDatabaseException) {
                self::assertStringContainsString('changes the connection charset', $wordPressDatabaseException->getMessage());
                self::assertStringContainsString('wpdb::set_charset()', $wordPressDatabaseException->getMessage());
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
        yield 'SET NAMES' => ['SET NAMES gbk', []];

        yield 'SET NAMES, quoted name and collation' => ["SET NAMES 'gbk' COLLATE 'gbk_chinese_ci'", []];

        yield 'SET NAMES with params' => ['SET NAMES gbk; SELECT ?', ['x']];

        yield 'lower case' => ['set names gbk', []];

        yield 'SET CHARACTER SET' => ['SET CHARACTER SET gbk', []];

        yield 'SET CHARACTER SET, comment between the words' => ['SET CHARACTER/* x */SET gbk', []];

        yield 'SET CHARSET' => ['SET CHARSET gbk', []];

        yield 'leading whitespace and comments' => ["  /* a */ # b\n -- c\n\tSET NAMES gbk", []];

        yield 'comment between SET and NAMES' => ['SET/**/NAMES gbk', []];

        yield 'after a statement separator' => ['SELECT 1; SET NAMES gbk', []];

        yield 'after a literal and a separator, with params' => ["SELECT 'a', ?; SET NAMES gbk", ['x']];

        yield 'NAMES in a list' => ['SET @a = 1, NAMES gbk', []];

        yield 'executable comment' => ['/*!40101 SET NAMES gbk */', []];

        yield 'executable comment, no space' => ['/*!40101SET NAMES gbk*/', []];

        yield 'MariaDB executable comment' => ['/*M!100000 SET NAMES gbk */', []];

        yield 'executable comment after a statement' => ['SELECT 1; /*!40101 SET character_set_client = gbk */', []];

        foreach (['character_set_client', 'character_set_connection', 'character_set_results', 'collation_connection'] as $variable) {
            $value = $variable === 'collation_connection' ? 'gbk_chinese_ci' : 'gbk';

            yield $variable . ', plain' => [sprintf('SET %s = %s', $variable, $value), []];

            yield $variable . ', SESSION' => [sprintf('SET SESSION %s = %s', $variable, $value), []];

            yield $variable . ', LOCAL' => [sprintf('SET LOCAL %s=%s', $variable, $value), []];

            yield $variable . ', GLOBAL' => [sprintf('SET GLOBAL %s = %s', $variable, $value), []];

            yield $variable . ', PERSIST' => [sprintf('SET PERSIST %s = %s', $variable, $value), []];

            yield $variable . ', @@' => [sprintf('SET @@%s = %s', $variable, $value), []];

            yield $variable . ', @@session.' => [sprintf('SET @@session.%s = %s', $variable, $value), []];

            yield $variable . ', @@local.' => [sprintf('SET @@LOCAL.%s = %s', $variable, $value), []];

            yield $variable . ', @@global.' => [sprintf('SET @@global.%s = %s', $variable, $value), []];

            yield $variable . ', :=' => [sprintf('SET %s := %s', $variable, $value), []];

            yield $variable . ', in a list' => [sprintf('SET @a = 1, %s = %s', $variable, $value), []];

            yield $variable . ', backticks' => [sprintf('SET @@session.`%s` = %s', $variable, $value), []];

            yield $variable . ', double quotes (ANSI_QUOTES)' => [sprintf('SET "%s" = \'%s\'', $variable, $value), []];

            yield $variable . ', @@SESSION. and double quotes, with params' => [sprintf('SET @@SESSION."%s" = ?', $variable), [$value]];

            yield $variable . ', upper case' => [sprintf('SET %s = %s', strtoupper($variable), $value), []];

            yield $variable . ', bound value' => [sprintf('SET %s = ?', $variable), [$value]];
        }

        yield 'comment before the =' => ['SET character_set_client /* x */ = gbk', []];

        yield 'list with comments and newlines' => ["SET\n  sql_mode = '', # keep\n  character_set_client = gbk", []];

        yield 'NBSP between SET and NAMES (latin1 whitespace)' => ["SET\xA0NAMES gbk", []];

        yield 'NBSP between SET and NAMES, with params' => ["SET\xA0NAMES gbk, @x = ?", ['a']];

        yield 'NBSP between CHARACTER and SET' => ["SET CHARACTER\xA0SET gbk", []];

        yield 'NBSP before SET and before the =' => ["\xA0SET\xA0character_set_client\xA0=\xA0gbk", []];

        yield 'NBSP after a separator' => ["SELECT 1;\xA0SET NAMES gbk", []];

        yield 'dash comment opened by NBSP (latin1), no params' => ["--\xA0x\nSET NAMES gbk", []];

        yield 'MariaDB anonymous block' => ['BEGIN NOT ATOMIC SET NAMES gbk; END', []];

        yield 'IF ... THEN' => ['IF 1 THEN SET character_set_client = gbk; END IF', []];

        yield 'IF ... ELSE' => ['IF 0 THEN SELECT 1; ELSE SET NAMES gbk; END IF', []];

        yield 'WHILE ... DO' => ['WHILE 0 DO SET CHARSET gbk; END WHILE', []];

        yield 'LOOP' => ['l: LOOP SET NAMES gbk; LEAVE l; END LOOP', []];

        yield 'REPEAT' => ['REPEAT SET NAMES gbk; UNTIL 1 END REPEAT', []];

        yield 'handler, one condition' => ['BEGIN NOT ATOMIC DECLARE CONTINUE HANDLER FOR SQLEXCEPTION SET NAMES gbk; SELECT 1; END', []];

        yield 'handler, SQLSTATE and a list' => ["BEGIN NOT ATOMIC DECLARE EXIT HANDLER FOR SQLSTATE VALUE '23000', NOT FOUND, 1062 SET @@character_set_client = gbk; END", []];

        yield 'handler, a one-word condition name in backticks' => ['BEGIN NOT ATOMIC DECLARE c CONDITION FOR 1146; DECLARE CONTINUE HANDLER FOR `c` SET NAMES gbk; SELECT * FROM nope; END', []];

        yield 'handler, a condition name in backticks that is not one word' => ['BEGIN NOT ATOMIC DECLARE `c-x` CONDITION FOR 1146; DECLARE CONTINUE HANDLER FOR `c-x` SET NAMES gbk; SELECT * FROM nope; END', []];

        yield 'handler, a double-quoted condition name (ANSI_QUOTES)' => ['BEGIN NOT ATOMIC DECLARE "c-x" CONDITION FOR 1146; DECLARE CONTINUE HANDLER FOR "c-x" SET NAMES gbk; SELECT * FROM nope; END', []];

        yield 'handler, a quoted name in a list, no space after FOR' => ['BEGIN NOT ATOMIC DECLARE CONTINUE HANDLER FOR`c`, `d e`,SQLWARNING SET character_set_client = gbk; SELECT 1; END', []];

        yield 'handler, quoted name with params' => ['BEGIN NOT ATOMIC DECLARE CONTINUE HANDLER FOR `c-x` SET NAMES gbk; SELECT ?; END', ['x']];

        yield 'handler, SQLSTATE literal after a backslash run' => ["SELECT 'x\\'; BEGIN NOT ATOMIC DECLARE EXIT HANDLER FOR SQLSTATE '23000' SET NAMES gbk; END", []];

        yield 'backslash run read by the mode, no params' => ["SELECT 'x\\'; SET NAMES gbk '", []];

        yield 'backslash run, comment before SET in the tail' => ["SELECT 'x\\'; /* ' */ SET NAMES gbk", []];

        // Known false positive, failing closed: after a quoted run with a
        // backslash the rest of the SQL counts as SQL, so a boundary word
        // and the words in a later literal start a statement there.
        yield 'known false positive: prose after a backslash literal, no params' => ["UPDATE wp_posts SET post_content = 'It\\'s easy: if you see mojibake, then SET NAMES utf8mb4.' WHERE ID = 1", []];

        // Known false positives, failing closed: BEGIN, ATOMIC and DO are
        // non-reserved words, so a table or alias with that name in front
        // of an UPDATE's SET reads as a statement boundary.
        yield 'known false positive: alias do before UPDATE ... SET charset' => ["UPDATE wp_orders do SET charset = 'utf8' WHERE id = 1", []];

        yield 'known false positive: alias AS atomic before SET names' => ["UPDATE wp_orders AS atomic SET names = 'x'", []];

        yield 'known false positive: table named begin' => ["UPDATE begin SET names = 'x' WHERE id = 1", []];

        yield 'backslash run, double quotes' => ['SELECT "x\" "; SET character_set_client = gbk', []];

        yield 'a ; inside a skipped MariaDB executable comment, then NAMES' => ['SET @a = 1 /*M!999999 ;*/, NAMES gbk', []];

        yield 'a ; inside a skipped executable comment, then collation_connection' => ['SET @a = 1 /*!99999 ;*/, collation_connection = gbk_chinese_ci', []];

        yield 'a ; inside a MariaDB-only comment MySQL skips, then NAMES' => ['SET /*M!;*/ NAMES gbk', []];
    }

    /**
     * @param array<int|string, mixed> $params
     */
    #[Test]
    #[DataProvider('allowed')]
    public function readsLiteralsCommentsAndClausesAreAllowed(string $sql, array $params): void
    {
        $this->adapter->fetchAll($sql, $params);

        self::assertCount(1, $this->wpdb->calls);
    }

    /**
     * @return iterable<string, array{string, array<int|string, mixed>}>
     */
    public static function allowed(): iterable
    {
        yield 'read of a variable' => ['SELECT @@character_set_client', []];

        yield 'read of a session variable' => ['SELECT @@session.character_set_connection, @@collation_connection', []];

        yield 'comparison in a read' => ["SELECT @@character_set_client = 'utf8mb4' AS ok", []];

        yield 'UPDATE ... SET names' => ['UPDATE t SET names = 1', []];

        yield 'UPDATE ... SET names, with params' => ['UPDATE t SET names = ? WHERE id = ?', ['x', 1]];

        yield 'UPDATE ... SET a column named like the variable' => ['UPDATE t SET character_set_client = ? WHERE id = 1', ['gbk']];

        yield 'UPDATE ... SET charset' => ['UPDATE t SET charset = 1, names = 2', []];

        yield 'ON DUPLICATE KEY UPDATE' => ['INSERT INTO t (names) VALUES (?) ON DUPLICATE KEY UPDATE names = VALUES(names)', ['x']];

        yield 'UPDATE ... SET with CASE' => ['UPDATE t SET a = CASE WHEN b THEN 1 ELSE 2 END, names = 3, charset = 4', []];

        yield 'SET of another variable in a block' => ["BEGIN NOT ATOMIC SET sql_mode = ''; UPDATE t SET names = 1; END", []];

        yield 'handler with a quoted condition name and a DML' => ['BEGIN NOT ATOMIC DECLARE CONTINUE HANDLER FOR `c-x` UPDATE t SET names = 1; SELECT 1; END', []];

        yield 'SET of another variable' => ["SET sql_mode = ''", []];

        yield 'CAST with CHARACTER SET in a SET' => ['SET @a = CAST(1 AS CHAR CHARACTER SET utf8mb4)', []];

        yield 'bound value' => ['SELECT ? AS a', ['SET NAMES gbk']];

        yield 'single-quoted literal' => ["SELECT 'SET NAMES gbk' AS a", []];

        yield 'literal with params' => ["SELECT 'SET NAMES gbk' AS a, ? AS b", ['x']];

        yield 'double-quoted one-word string in a read' => ['SELECT "character_set_client" AS a', []];

        yield 'UPDATE ... SET a double-quoted column named like the variable' => ['UPDATE t SET "character_set_client" = ? WHERE id = 1', ['gbk']];

        yield 'double-quoted literal' => ['SELECT "SET character_set_client = gbk" AS a', []];

        yield 'literal after a separator' => ["SELECT 1; SELECT 'SET NAMES gbk'", []];

        yield 'block comment' => ['SELECT 1 /* ; SET NAMES gbk */', []];

        yield 'hash comment' => ["SELECT 1 # ; SET NAMES gbk\n", []];

        yield 'dash comment' => ["SELECT 1 -- ; SET NAMES gbk\n", []];

        yield 'backtick identifier' => ['SELECT 1 AS `; SET NAMES gbk`', []];

        yield 'UTF-8 text in a literal after SET of another variable' => ["SET @a = 'caf\u{e9}', @b = 1", []];

        yield 'UTF-8 alias next to the word NAMES' => ["SELECT 1 AS \u{e9}names", []];

        yield 'the known false positive with the quote doubled' => ["UPDATE wp_posts SET post_content = 'It''s easy: if you see mojibake, then SET NAMES utf8mb4.' WHERE ID = 1", []];

        yield 'the known false positive with the alias in backticks' => ["UPDATE wp_orders `do` SET charset = 'utf8' WHERE id = 1", []];

        yield 'part of a word' => ['SELECT 1 AS RESET_NAMES, 2 AS my_character_set_client', []];
    }
}
