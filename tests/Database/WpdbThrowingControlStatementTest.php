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

use LogicException;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use wpdb;

/**
 * A `query` filter, a drop-in or mysqli strict reporting can make
 * `$wpdb->query()` throw instead of returning false. A transaction control
 * statement that throws must not leave the transaction open on the session
 * while the depth is back at 0: the adapter sends a plain `ROLLBACK` and
 * rethrows.
 *
 * @internal
 */
final class WpdbThrowingControlStatementTest extends TestCase
{
    #[Test]
    #[DataProvider('statements')]
    public function aControlStatementThatThrowsRollsBackTheTransaction(string $throwing, bool $nested): void
    {
        $wpdb = $this->throwingOn($throwing);
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        try {
            $adapter->transaction(static function (WpdbConnectionAdapter $connection) use ($nested): void {
                $connection->execute('INSERT INTO wp_t (a) VALUES (1)');

                if ($nested) {
                    $connection->transaction(static function (WpdbConnectionAdapter $inner): void {
                        $inner->execute('INSERT INTO wp_t (a) VALUES (2)');
                    });
                }
            });
            self::fail('The boundary did not throw.');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('driver threw', $runtimeException->getMessage() . ($runtimeException->getPrevious()?->getMessage() ?? ''));
        }

        self::assertSame(0, $adapter->transactionDepth());
        self::assertContains($throwing . ' (threw)', $wpdb->sent);
        self::assertSame('ROLLBACK', $wpdb->sent[array_key_last($wpdb->sent)], (string) json_encode($wpdb->sent));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function statements(): iterable
    {
        yield 'the outermost savepoint' => ['SAVEPOINT wp_adapter_sp_0', false];

        yield 'the release of the outermost savepoint' => ['RELEASE SAVEPOINT wp_adapter_sp_0', false];

        yield 'commit' => ['COMMIT', false];

        yield 'a nested savepoint' => ['SAVEPOINT wp_adapter_sp_1', true];

        yield 'the release of a nested savepoint' => ['RELEASE SAVEPOINT wp_adapter_sp_1', true];
    }

    #[Test]
    public function anOuterBoundaryThatCatchesTheNestedFailureDoesNotCommit(): void
    {
        $wpdb = $this->throwingOn('SAVEPOINT wp_adapter_sp_1');
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        try {
            $adapter->transaction(static function (WpdbConnectionAdapter $connection): void {
                $connection->execute('INSERT INTO wp_t (a) VALUES (1)');

                try {
                    $connection->transaction(static function (): void {});
                } catch (RuntimeException) {
                    // The work goes on, as if the nested step were optional.
                }
            });
            self::fail('The outer boundary committed after the whole transaction was rolled back.');
        } catch (RuntimeException) {
            // Expected: the transaction ended, so the outer boundary cannot commit.
        }

        self::assertSame(0, $adapter->transactionDepth());
        self::assertNotContains('COMMIT', $wpdb->sent);
    }

    #[Test]
    public function aRollbackThatThrowsIsNotSentAgain(): void
    {
        $wpdb = $this->throwingOn('ROLLBACK');
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        try {
            $adapter->transaction(static function (WpdbConnectionAdapter $connection): never {
                $connection->execute('INSERT INTO wp_t (a) VALUES (1)');

                throw new LogicException('work');
            });
        } catch (LogicException|RuntimeException) {
            // Either is fine: the point is what was sent.
        }

        self::assertSame(0, $adapter->transactionDepth());
        self::assertSame(1, count(array_filter($wpdb->sent, static fn (string $sql): bool => str_starts_with($sql, 'ROLLBACK') && !str_starts_with($sql, 'ROLLBACK TO'))));
    }

    private function throwingOn(string $statement): wpdb
    {
        return new class($statement) extends wpdb {
            public function __construct(private readonly string $throwing) {}

            public function query(string $query): bool|int
            {
                if ($this->answers($query, $answer)) {
                    return $answer;
                }

                if ($query === $this->throwing) {
                    $this->sent[] = $query . ' (threw)';

                    throw new RuntimeException('driver threw');
                }

                return parent::query($query) === false ? false : 1;
            }
        };
    }
}
