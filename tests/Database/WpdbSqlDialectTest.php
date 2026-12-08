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

use InvalidArgumentException;
use Middag\WordPress\Database\WpdbSqlDialect;
use Middag\WordPress\Database\WpTableNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * @internal
 */
#[CoversClass(WpdbSqlDialect::class)]
final class WpdbSqlDialectTest extends TestCase
{
    #[Test]
    public function tablePrependsThePrefixToLogicalNames(): void
    {
        $dialect = $this->dialect();

        self::assertSame('wp_posts', $dialect->table('posts'));
    }

    #[Test]
    public function tableTakesLogicalNamesOnly(): void
    {
        $dialect = $this->dialect();

        self::assertSame('wp_posts', $dialect->table('posts'));
        self::assertSame('wp_wp_posts', $dialect->table('wp_posts'), 'a physical name is prefixed again');
    }

    #[Test]
    public function tableAppliesThePluginPrefixAfterTheSitePrefix(): void
    {
        $dialect = new WpdbSqlDialect(new WpTableNames(new wpdb(), 'acme_'));

        self::assertSame('wp_acme_items', $dialect->table('items'));
    }

    #[Test]
    public function inClauseEmitsNamedPlaceholdersAndParams(): void
    {
        [$sql, $params] = $this->dialect()->inClause([10, 20, 30]);

        self::assertSame('IN (:p0,:p1,:p2)', $sql);
        self::assertSame(['p0' => 10, 'p1' => 20, 'p2' => 30], $params);
    }

    #[Test]
    public function inClauseHonoursACustomPrefix(): void
    {
        [$sql, $params] = $this->dialect()->inClause(['a'], 'x');

        self::assertSame('IN (:x0)', $sql);
        self::assertSame(['x0' => 'a'], $params);
    }

    #[Test]
    public function emptyInClauseEmitsANeverTruePredicate(): void
    {
        [$sql, $params] = $this->dialect()->inClause([]);

        self::assertSame('IN (NULL)', $sql);
        self::assertSame([], $params);
    }

    #[Test]
    public function compareTextIsAPassthroughOnMysql(): void
    {
        self::assertSame('body', $this->dialect()->compareText('body'));
    }

    #[Test]
    public function limitOffsetCoversAllCombinations(): void
    {
        $dialect = $this->dialect();

        self::assertSame('', $dialect->limitOffset(null, null));
        self::assertSame(' LIMIT 5', $dialect->limitOffset(5, null));
        self::assertSame(' LIMIT 5 OFFSET 10', $dialect->limitOffset(5, 10));
        self::assertSame(sprintf(' LIMIT %d OFFSET 10', PHP_INT_MAX), $dialect->limitOffset(null, 10));
        self::assertSame(' LIMIT 0', $dialect->limitOffset(-3, null), 'negative limit is clamped to zero');
        self::assertSame(' LIMIT 5 OFFSET 0', $dialect->limitOffset(5, -1), 'negative offset is clamped to zero');
    }

    #[Test]
    public function lockClauseMapsKnownModesAndIgnoresOthers(): void
    {
        $dialect = $this->dialect();

        self::assertSame(' FOR UPDATE', $dialect->lockClause('update'));
        self::assertSame(' LOCK IN SHARE MODE', $dialect->lockClause('share'));
        self::assertSame('', $dialect->lockClause('nope'));
    }

    #[Test]
    public function upsertClauseOverwritesListedColumnsWithInsertedValues(): void
    {
        $clause = $this->dialect()->upsertClause(['slug'], ['title', 'body']);

        self::assertSame(' ON DUPLICATE KEY UPDATE `title` = VALUES(`title`), `body` = VALUES(`body`)', $clause);
    }

    #[Test]
    public function upsertClauseWithNoUpdateColumnsEmitsANoOpAssignment(): void
    {
        $dialect = $this->dialect();

        self::assertSame(' ON DUPLICATE KEY UPDATE `slug` = `slug`', $dialect->upsertClause(['slug'], []));
        self::assertSame(' ON DUPLICATE KEY UPDATE `id` = `id`', $dialect->upsertClause([], []), 'falls back to id');
    }

    #[Test]
    public function upsertClauseRefusesAColumnThatIsNotABareIdentifier(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->dialect()->upsertClause(['slug'], ['title = 1; DROP TABLE x']);
    }

    /**
     * @param list<string> $uniqueBy
     * @param list<string> $update
     */
    #[Test]
    #[DataProvider('backtickBreakouts')]
    public function upsertClauseRefusesABacktickBreakoutInEitherList(array $uniqueBy, array $update): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->dialect()->upsertClause($uniqueBy, $update);
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function backtickBreakouts(): iterable
    {
        $breakout = 'x` = 1; DROP TABLE y; --';

        yield 'update column' => [['slug'], [$breakout]];

        yield 'unique column with no update' => [[$breakout], []];

        yield 'unique column with updates' => [[$breakout], ['title']];
    }

    #[Test]
    public function quoteIdentifierWrapsAPlainNameInBackticks(): void
    {
        $dialect = $this->dialect();

        self::assertSame('`title`', $dialect->quoteIdentifier('title'));
        self::assertSame('`order`', $dialect->quoteIdentifier('order'));
        self::assertSame('`createdAt`', $dialect->quoteIdentifier('createdAt'));
    }

    #[Test]
    public function quoteIdentifierQuotesADottedNameAsOneSegment(): void
    {
        self::assertSame('`db.tbl`', $this->dialect()->quoteIdentifier('db.tbl'));
        self::assertSame('`a``b.c`', $this->dialect()->quoteIdentifier('a`b.c'));
    }

    #[Test]
    public function quoteIdentifierDoublesAnInnerBacktick(): void
    {
        self::assertSame('`a``b`', $this->dialect()->quoteIdentifier('a`b'));
        self::assertSame('``````', $this->dialect()->quoteIdentifier('``'));
    }

    #[Test]
    public function quoteIdentifierKeepsUnicodeAsIs(): void
    {
        self::assertSame('`título`', $this->dialect()->quoteIdentifier('título'));
        self::assertSame('`表.列`', $this->dialect()->quoteIdentifier('表.列'));
    }

    #[Test]
    public function quoteIdentifierRefusesANulByte(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->dialect()->quoteIdentifier("a\0b");
    }

    private function dialect(): WpdbSqlDialect
    {
        return new WpdbSqlDialect(new WpTableNames(new wpdb(), ''));
    }
}
