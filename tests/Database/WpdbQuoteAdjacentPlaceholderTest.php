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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * A placeholder next to a quote stays one bound literal: the adapter writes a
 * space between the literal and the quote, so the two never merge into one
 * quoted run (MySQL and MariaDB concatenate the adjacent literals). Comment
 * markers and escaped quotes inside a literal do not shift the bindings, and
 * `$wpdb->prepare()` is never called.
 *
 * @internal
 */
#[CoversClass(WpdbConnectionAdapter::class)]
final class WpdbQuoteAdjacentPlaceholderTest extends TestCase
{
    private const string PAYLOAD = ',USER() AS injected,';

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
    #[DataProvider('forms')]
    public function theValueIsBoundAsOneLiteral(string $sql, array $params, string $query): void
    {
        $this->adapter->fetch($sql, $params);

        self::assertSame(['get_row'], array_column($this->wpdb->calls, 'method'));
        self::assertSame([$query], $this->wpdb->sent);
    }

    /**
     * @return iterable<string, array{string, array<int|string, mixed>, string}>
     */
    public static function forms(): iterable
    {
        $p = [self::PAYLOAD];
        $n = ['x' => self::PAYLOAD];
        $bound = "',USER() AS injected,'";

        yield 'between two single-quoted literals, positional' => [
            "SELECT 'a'?'b' AS v",
            $p,
            "SELECT 'a' {$bound} 'b' AS v",
        ];

        yield 'between two single-quoted literals, named' => [
            "SELECT 'a':x'b' AS v",
            $n,
            "SELECT 'a' {$bound} 'b' AS v",
        ];

        yield 'between two empty literals' => [
            "SELECT ''?'' AS v",
            $p,
            "SELECT '' {$bound} '' AS v",
        ];

        yield 'between two double-quoted literals' => [
            'SELECT "a"?"b" AS v',
            $p,
            "SELECT \"a\" {$bound} \"b\" AS v",
        ];

        yield 'between two percent literals' => [
            "SELECT '%'?'%' AS v",
            $p,
            "SELECT '%' {$bound} '%' AS v",
        ];

        yield 'after a literal only, named' => [
            "SELECT 'a':x AS v",
            $n,
            "SELECT 'a' {$bound} AS v",
        ];

        yield 'before a literal only, positional' => [
            "SELECT ?'b' AS v",
            $p,
            "SELECT {$bound} 'b' AS v",
        ];

        yield 'double dash inside a literal' => [
            "SELECT 'a -- b' AS c, ? AS v",
            $p,
            "SELECT 'a -- b' AS c, {$bound} AS v",
        ];

        yield 'block comment opener inside a literal' => [
            "SELECT 'x /* y' AS c, :x AS v",
            $n,
            "SELECT 'x /* y' AS c, {$bound} AS v",
        ];

        yield 'hash inside a literal' => [
            "SELECT 'p # q' AS c, ? AS v",
            $p,
            "SELECT 'p # q' AS c, {$bound} AS v",
        ];

        yield 'backslash-escaped quote, then a placeholder' => [
            "SELECT 'it\\'s' AS c, ? AS v",
            $p,
            "SELECT 'it\\'s' AS c, {$bound} AS v",
        ];

        yield 'doubled quote, then a placeholder' => [
            "SELECT 'it''s' AS c, :x AS v",
            $n,
            "SELECT 'it''s' AS c, {$bound} AS v",
        ];

        yield 'backslash-escaped quote right before a placeholder' => [
            "SELECT 'it\\''? AS v",
            $p,
            "SELECT 'it\\'' {$bound} AS v",
        ];

        yield 'after a percent sign, positional' => [
            'SELECT 10%? AS v',
            $p,
            "SELECT 10%{$bound} AS v",
        ];

        yield 'after a percent sign, named' => [
            'SELECT 10%:x AS v',
            $n,
            "SELECT 10%{$bound} AS v",
        ];

        yield 'doubled quote right before a placeholder' => [
            "SELECT 'it'''?'' AS v",
            $p,
            "SELECT 'it''' {$bound} '' AS v",
        ];
    }
}
