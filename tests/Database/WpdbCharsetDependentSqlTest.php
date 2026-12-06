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
 * The walker reads bytes; the server reads characters of the connection
 * charset. Where the two could disagree on a comment or a quote, SQL with
 * parameters is refused before `$wpdb` is asked for anything: `--` followed
 * by a byte above 0x7F (latin1 reads 0xA0 as a space), a NUL byte, and, on a
 * charset whose characters can end in an ASCII byte, a byte above 0x7F
 * outside a quoted string.
 *
 * @internal
 */
#[CoversClass(WpdbConnectionAdapter::class)]
final class WpdbCharsetDependentSqlTest extends TestCase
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
    public function charsetDependentSqlWithParamsIsRefused(string $charset, string $sql, array $params, string $message): void
    {
        $this->wpdb->charset = $charset;

        try {
            $this->adapter->fetchAll($sql, $params);
            self::fail('The SQL must be refused.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString($message, $wordPressDatabaseException->getMessage());
        }

        self::assertSame([], $this->wpdb->calls);
        self::assertSame([], $this->wpdb->escaped);
    }

    /**
     * @return iterable<string, array{string, string, array<int|string, mixed>, string}>
     */
    public static function refused(): iterable
    {
        // latin1: the server reads "--\xA0" as a comment, the walker would
        // read it as SQL and bind the placeholder inside it.
        yield 'dash dash NBSP' => ['latin1', "SELECT 1 --\xA0 ?\n, ?", [1, 2], '"--" followed by a byte above 0x7F'];

        yield 'dash dash UTF-8 NBSP' => ['utf8mb4', "SELECT 1 --\xC2\xA0 ?\n, ?", [1, 2], '"--" followed by a byte above 0x7F'];

        yield 'NUL in a hash comment' => ['utf8mb4', "SELECT ? # x\0 '\n, '", [1], 'A NUL byte'];

        yield 'NUL in a dash comment' => ['utf8mb4', "SELECT ? -- x\0 '\n, '", [1], 'A NUL byte'];

        yield 'NUL in SQL text' => ['utf8mb4', "SELECT ?\0", [1], 'A NUL byte'];

        // GBK 0x95 0x60 is one character: the walker would read 0x60 as a backtick.
        yield 'GBK trail backtick' => ['gbk', "SELECT 1 AS a\x95\x60, ? AS b", [1], 'A byte above 0x7F outside a quoted string'];

        yield 'SJIS in a backtick identifier' => ['sjis', "SELECT 1 AS `a\x95\x60`, ? AS b", [1], 'A byte above 0x7F outside a quoted string'];

        yield 'Big5 upper case' => ['BIG5', "SELECT 1 AS a\xA4\x60, ? AS b", [1], 'A byte above 0x7F outside a quoted string'];

        yield 'empty charset' => ['', "SELECT 1 AS \xC3\xA9, ? AS b", [1], 'A byte above 0x7F outside a quoted string'];

        // A name the server rejected leaves the connection on the server
        // default charset, which may be GBK.
        yield 'unknown charset' => ['x-unknown', "SELECT 1 AS a\x95\x60, ? AS b", [1], 'A byte above 0x7F outside a quoted string'];

        yield 'cp936 alias' => ['cp936', "SELECT 1 AS a\x95\x60, ? AS b", [1], 'A byte above 0x7F outside a quoted string'];

        yield 'big5hkscs' => ['big5hkscs', "SELECT 1 AS a\xA4\x60, ? AS b", [1], 'A byte above 0x7F outside a quoted string'];

        // MySQL reads euckr with the CP949 extension: trail bytes include ASCII letters.
        yield 'euckr' => ['euckr', "SELECT 1 AS a\x81\x41, ? AS b", [1], 'A byte above 0x7F outside a quoted string'];
    }

    /**
     * @param array<int|string, mixed> $params
     */
    #[Test]
    #[DataProvider('allowed')]
    public function sqlTheServerReadsAsTheWalkerDoesIsSent(string $charset, string $sql, array $params): void
    {
        $this->wpdb->charset = $charset;

        $this->adapter->fetchAll($sql, $params);

        self::assertCount(1, $this->wpdb->calls);
    }

    /**
     * @return iterable<string, array{string, string, array<int|string, mixed>}>
     */
    public static function allowed(): iterable
    {
        yield 'dash dash space' => ['latin1', "SELECT 1 -- \xA0 note\n, ?", [1]];

        yield 'NUL without params' => ['utf8mb4', "SELECT 1 # x\0\n", []];

        yield 'UTF-8 outside a string' => ['utf8mb4', "SELECT 1 AS \xC3\xA9, ? AS b", [1]];

        yield 'utf8mb3 upper case outside a string' => ['UTF8MB3', "SELECT 1 AS \xC3\xA9, ? AS b", [1]];

        yield 'latin1 outside a string' => ['latin1', "SELECT 1 AS \xE9, ? AS b", [1]];

        yield 'EUC-JP outside a string' => ['ujis', "SELECT 1 AS \xA4\xA2, ? AS b", [1]];

        yield 'GBK inside a string' => ['gbk', "SELECT '\x95\x60' AS a, ? AS b", [1]];

        yield 'GBK in a comment' => ['gbk', "SELECT 1 /* \x95\x60 */, ? AS b", [1]];

        yield 'GBK without params' => ['gbk', "SELECT 1 AS a\x95\x60", []];

        yield 'NUL in a bound value' => ['utf8mb4', 'SELECT ? AS a', ["x\0y"]];
    }
}
