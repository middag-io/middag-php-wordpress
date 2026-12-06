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
use Middag\Framework\Database\Contract\SqlDialectInterface;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * A table or a column key that is not a bare identifier is refused before
 * `$wpdb` is called, and never escaped.
 *
 * @internal
 */
#[CoversClass(WpdbConnectionAdapter::class)]
#[CoversClass(WpTableNames::class)]
final class WpdbIdentifierValidationTest extends TestCase
{
    /**
     * @param callable(WpdbConnectionAdapter): mixed $call
     */
    #[Test]
    #[DataProvider('badIdentifiers')]
    public function refusesBeforeWpdbIsCalled(callable $call): void
    {
        $wpdb = new wpdb();
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        try {
            $call($adapter);
            self::fail('The identifier must be refused.');
        } catch (InvalidArgumentException) {
            self::assertSame([], $wpdb->calls, 'wpdb must not be called.');
        }
    }

    /**
     * @return iterable<string, array{callable(WpdbConnectionAdapter): mixed}>
     */
    public static function badIdentifiers(): iterable
    {
        $key = 'a; DROP';
        $table = 't; DROP';

        yield 'insert key' => [static fn (WpdbConnectionAdapter $a): int => $a->insert('t', [$key => 1])];

        yield 'update key' => [static fn (WpdbConnectionAdapter $a) => $a->update('t', ['id' => 1, $key => 1])];

        yield 'delete key' => [static fn (WpdbConnectionAdapter $a) => $a->delete('t', [$key => 1])];

        yield 'find key' => [static fn (WpdbConnectionAdapter $a): ?array => $a->find('t', [$key => 1])];

        yield 'findAll key' => [static fn (WpdbConnectionAdapter $a): array => $a->findAll('t', [$key => 1])];

        yield 'insert table' => [static fn (WpdbConnectionAdapter $a): int => $a->insert($table, ['a' => 1])];

        yield 'update table' => [static fn (WpdbConnectionAdapter $a) => $a->update($table, ['id' => 1, 'a' => 1])];

        yield 'delete table' => [static fn (WpdbConnectionAdapter $a) => $a->delete($table, ['a' => 1])];

        yield 'find table' => [static fn (WpdbConnectionAdapter $a): ?array => $a->find($table, ['a' => 1])];

        yield 'findAll table' => [static fn (WpdbConnectionAdapter $a): array => $a->findAll($table, ['a' => 1])];

        // A bad key hides in the middle of an otherwise fine record.
        yield 'insert later key' => [static fn (WpdbConnectionAdapter $a): int => $a->insert('t', ['ok' => 1, 'a b' => 2])];

        yield 'find numeric key' => [static fn (WpdbConnectionAdapter $a): ?array => $a->find('t', [0 => 1])];

        yield 'find trailing newline' => [static fn (WpdbConnectionAdapter $a): ?array => $a->find('t', ["a\n" => 1])];

        yield 'insert key over 64 characters' => [static fn (WpdbConnectionAdapter $a): int => $a->insert('t', [str_repeat('k', 65) => 1])];

        yield 'find key over 64 characters' => [static fn (WpdbConnectionAdapter $a): ?array => $a->find('t', [str_repeat('k', 65) => 1])];

        yield 'insert table over 64 characters' => [static fn (WpdbConnectionAdapter $a): int => $a->insert(str_repeat('t', 65), ['a' => 1])];

        yield 'insert table whose physical name is over 64 characters' => [static fn (WpdbConnectionAdapter $a): int => $a->insert(str_repeat('t', 62), ['a' => 1])];
    }

    #[Test]
    public function aBareKeyAndTableAreAccepted(): void
    {
        $wpdb = new wpdb();
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        $adapter->insert('items', ['_a1' => 1, 'B2' => 2]);

        self::assertSame('insert', $wpdb->calls[0]['method']);
    }

    #[Test]
    public function a64CharacterKeyIsAcceptedAndAHugeOneIsNotEchoedWhole(): void
    {
        $wpdb = new wpdb();
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        $adapter->insert('items', [str_repeat('k', 64) => 1]);
        self::assertSame('insert', $wpdb->calls[0]['method']);

        try {
            $adapter->insert('items', [str_repeat('k', 4000) => 1]);
            self::fail('The key must be refused.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            self::assertLessThan(200, \strlen($invalidArgumentException->getMessage()));
            self::assertStringContainsString(str_repeat('k', 64) . '…', $invalidArgumentException->getMessage());
        }
    }

    #[Test]
    public function anInjectedDialectCannotLetAnUncheckedTableThrough(): void
    {
        $wpdb = new wpdb();
        $tables = new WpTableNames($wpdb, '');
        $permissive = new class implements SqlDialectInterface {
            public function table(string $logicalName): string
            {
                return $logicalName;
            }

            public function inClause(array $values, string $prefix = 'p'): array
            {
                return ['', []];
            }

            public function compareText(string $column): string
            {
                return $column;
            }

            public function quoteIdentifier(string $segment): string
            {
                return $segment;
            }

            public function limitOffset(?int $limit, ?int $offset): string
            {
                return '';
            }

            public function lockClause(string $mode): string
            {
                return '';
            }

            public function upsertClause(array $uniqueBy, array $update): string
            {
                return '';
            }
        };

        $this->expectException(InvalidArgumentException::class);

        try {
            (new WpdbConnectionAdapter($wpdb, $tables, $permissive))->findAll('t; DROP');
        } finally {
            self::assertSame([], $wpdb->calls);
        }
    }
}
