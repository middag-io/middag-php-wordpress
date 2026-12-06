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
 * SQL comments are opaque to the placeholder walker: no placeholder inside a
 * comment is bound, a quote inside a comment does not open a literal, and a
 * bound value can never close a comment early.
 *
 * @internal
 */
#[CoversClass(WpdbConnectionAdapter::class)]
final class WpdbCommentPlaceholderTest extends TestCase
{
    private const string PAYLOAD = '*/ OR 1=1 #';

    private wpdb $wpdb;

    private WpdbConnectionAdapter $adapter;

    protected function setUp(): void
    {
        $this->wpdb = new wpdb();
        $this->adapter = new WpdbConnectionAdapter($this->wpdb, new WpTableNames($this->wpdb, ''));
    }

    /**
     * @param array<int|string, mixed> $params
     * @param list<mixed>              $args
     */
    #[Test]
    #[DataProvider('commentForms')]
    public function aPlaceholderInsideACommentIsNotBoundAndOnesAfterItAre(string $sql, array $params, string $template, array $args, string $query): void
    {
        $this->adapter->fetchAll($sql, $params);

        self::assertSame('prepare', $this->wpdb->calls[0]['method']);
        self::assertSame($template, $this->wpdb->calls[0]['args'][0]);
        self::assertSame($args, array_slice($this->wpdb->calls[0]['args'], 1));
        self::assertSame('get_results', $this->wpdb->calls[1]['method']);
        self::assertSame($query, $this->wpdb->calls[1]['args'][0]);
    }

    /**
     * @return iterable<string, array{string, array<int|string, mixed>, string, list<mixed>, string}>
     */
    public static function commentForms(): iterable
    {
        $payload = self::PAYLOAD;

        yield 'block comment, positional' => [
            'SELECT * FROM wp_t WHERE owner = ? /* right? */ AND status = ?',
            ['alice', $payload],
            'SELECT * FROM wp_t WHERE owner = %s /* right? */ AND status = %s',
            ['alice', $payload],
            "SELECT * FROM wp_t WHERE owner = 'alice' /* right? */ AND status = '*/ OR 1=1 #'",
        ];

        yield 'block comment, named' => [
            'SELECT * FROM wp_t WHERE owner = :o /* :s */ AND status = :s',
            ['o' => 'alice', 's' => $payload],
            'SELECT * FROM wp_t WHERE owner = %s /* :s */ AND status = %s',
            ['alice', $payload],
            "SELECT * FROM wp_t WHERE owner = 'alice' /* :s */ AND status = '*/ OR 1=1 #'",
        ];

        yield 'unterminated block comment, positional' => [
            'SELECT * FROM wp_t WHERE owner = ? /* ? :s',
            ['alice', $payload],
            'SELECT * FROM wp_t WHERE owner = %s /* ? :s',
            ['alice'],
            "SELECT * FROM wp_t WHERE owner = 'alice' /* ? :s",
        ];

        yield 'unterminated block comment, named' => [
            'SELECT * FROM wp_t WHERE owner = :o /* :s',
            ['o' => 'alice', 's' => $payload],
            'SELECT * FROM wp_t WHERE owner = %s /* :s',
            ['alice'],
            "SELECT * FROM wp_t WHERE owner = 'alice' /* :s",
        ];

        yield 'optimizer hint, positional' => [
            'SELECT /*+ MAX_EXECUTION_TIME(1000) ? */ * FROM wp_t WHERE owner = ?',
            ['alice'],
            'SELECT /*+ MAX_EXECUTION_TIME(1000) ? */ * FROM wp_t WHERE owner = %s',
            ['alice'],
            "SELECT /*+ MAX_EXECUTION_TIME(1000) ? */ * FROM wp_t WHERE owner = 'alice'",
        ];

        yield 'double dash with an apostrophe, positional' => [
            "SELECT * FROM wp_t WHERE owner = ? -- don't\nAND note = 'x?y' AND status = ?",
            ['alice', $payload],
            "SELECT * FROM wp_t WHERE owner = %s -- don't\nAND note = 'x?y' AND status = %s",
            ['alice', $payload],
            "SELECT * FROM wp_t WHERE owner = 'alice' -- don't\nAND note = 'x?y' AND status = '*/ OR 1=1 #'",
        ];

        yield 'double dash with an apostrophe, named' => [
            "SELECT * FROM wp_t WHERE owner = :o -- don't :s\nAND note = 'x:s' AND status = :s",
            ['o' => 'alice', 's' => $payload],
            "SELECT * FROM wp_t WHERE owner = %s -- don't :s\nAND note = 'x:s' AND status = %s",
            ['alice', $payload],
            "SELECT * FROM wp_t WHERE owner = 'alice' -- don't :s\nAND note = 'x:s' AND status = '*/ OR 1=1 #'",
        ];

        yield 'double dash then a tab, positional' => [
            "SELECT * FROM wp_t WHERE owner = ? --\t?\nAND status = ?",
            ['alice', $payload],
            "SELECT * FROM wp_t WHERE owner = %s --\t?\nAND status = %s",
            ['alice', $payload],
            "SELECT * FROM wp_t WHERE owner = 'alice' --\t?\nAND status = '*/ OR 1=1 #'",
        ];

        yield 'double dash at the end, positional' => [
            'SELECT * FROM wp_t WHERE owner = ? --',
            ['alice'],
            'SELECT * FROM wp_t WHERE owner = %s --',
            ['alice'],
            "SELECT * FROM wp_t WHERE owner = 'alice' --",
        ];

        yield 'hash with an apostrophe, positional' => [
            "SELECT * FROM wp_t WHERE owner = ? # it's ?\nAND note = 'x?y' AND status = ?",
            ['alice', $payload],
            "SELECT * FROM wp_t WHERE owner = %s # it's ?\nAND note = 'x?y' AND status = %s",
            ['alice', $payload],
            "SELECT * FROM wp_t WHERE owner = 'alice' # it's ?\nAND note = 'x?y' AND status = '*/ OR 1=1 #'",
        ];

        yield 'hash with an apostrophe, named' => [
            "SELECT * FROM wp_t WHERE owner = :o # it's :s\nAND note = 'x:s' AND status = :s",
            ['o' => 'alice', 's' => $payload],
            "SELECT * FROM wp_t WHERE owner = %s # it's :s\nAND note = 'x:s' AND status = %s",
            ['alice', $payload],
            "SELECT * FROM wp_t WHERE owner = 'alice' # it's :s\nAND note = 'x:s' AND status = '*/ OR 1=1 #'",
        ];

        yield 'hash at the end, named' => [
            'SELECT * FROM wp_t WHERE owner = :o # :s',
            ['o' => 'alice', 's' => $payload],
            'SELECT * FROM wp_t WHERE owner = %s # :s',
            ['alice'],
            "SELECT * FROM wp_t WHERE owner = 'alice' # :s",
        ];

        yield 'a percent in a comment is doubled' => [
            "SELECT * FROM wp_t /* 50%s */ WHERE owner = ? # %d\n-- %1\$s\n",
            ['alice'],
            "SELECT * FROM wp_t /* 50%%s */ WHERE owner = %s # %%d\n-- %%1\$s\n",
            ['alice'],
            "SELECT * FROM wp_t /* 50%s */ WHERE owner = 'alice' # %d\n-- %1\$s\n",
        ];
    }

    /**
     * Two dashes without whitespace after them are two minus signs in MySQL,
     * so the placeholder after them is still bound.
     */
    #[Test]
    public function twoDashesWithoutWhitespaceAreNotAComment(): void
    {
        $this->adapter->fetchAll('SELECT * FROM wp_t WHERE a = 5--? AND b = 5--:b', [1]);

        self::assertSame('SELECT * FROM wp_t WHERE a = 5--%d AND b = 5--:b', $this->wpdb->calls[0]['args'][0]);

        $this->wpdb->calls = [];
        $this->adapter->fetchAll('SELECT * FROM wp_t WHERE a = 5--:a', ['a' => 1]);

        self::assertSame('SELECT * FROM wp_t WHERE a = 5--%d', $this->wpdb->calls[0]['args'][0]);
    }

    /**
     * A comment marker inside a quoted run is part of the literal.
     */
    #[Test]
    public function aCommentMarkerInsideAQuotedRunIsPartOfTheLiteral(): void
    {
        $this->adapter->fetchAll("SELECT * FROM wp_t WHERE a = '/* -- #' AND `b#` = ? AND c = \"--\"", ['x']);

        self::assertSame("SELECT * FROM wp_t WHERE a = '/* -- #' AND `b#` = %s AND c = \"--\"", $this->wpdb->calls[0]['args'][0]);
    }

    /**
     * The server reads the text of an executable comment as SQL, so with
     * params it is refused before `$wpdb` is called.
     *
     * @param array<int|string, mixed> $params
     */
    #[Test]
    #[DataProvider('executableComments')]
    public function anExecutableCommentIsRefusedWithParams(string $sql, array $params): void
    {
        try {
            $this->adapter->fetchAll($sql, $params);
            self::fail('An executable comment must be refused.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('executable comment', $wordPressDatabaseException->getMessage());
        }

        self::assertSame([], $this->wpdb->calls);
    }

    /**
     * @return iterable<string, array{string, array<int|string, mixed>}>
     */
    public static function executableComments(): iterable
    {
        yield 'mysql, positional' => ['SELECT * FROM wp_t WHERE owner = ? /*! AND status = ? */', ['alice', self::PAYLOAD]];

        yield 'mysql versioned, named' => ['SELECT * FROM wp_t WHERE owner = :o /*!80000 AND status = :s */', ['o' => 'alice', 's' => self::PAYLOAD]];

        yield 'mariadb, positional' => ['SELECT * FROM wp_t WHERE owner = ? /*M!100100 AND 1 */', ['alice']];

        yield 'mariadb lower case, named' => ['SELECT * FROM wp_t WHERE owner = :o /*m! AND 1 */', ['o' => 'alice']];
    }

    #[Test]
    public function anExecutableCommentWithoutParamsIsSentAsGiven(): void
    {
        $this->adapter->fetchAll('SELECT /*! SQL_NO_CACHE */ * FROM wp_t');

        self::assertSame([['method' => 'get_results', 'args' => ['SELECT /*! SQL_NO_CACHE */ * FROM wp_t', ARRAY_A]]], $this->wpdb->calls);
    }
}
