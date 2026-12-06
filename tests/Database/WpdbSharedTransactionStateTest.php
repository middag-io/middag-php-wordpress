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
use Middag\WordPress\Database\WpTransactionManager;
use Middag\WordPress\Exception\WordPressDatabaseException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use wpdb;

/**
 * Two products on one site each build their own adapter over the one global
 * `$wpdb`: the transaction state belongs to the connection, so a boundary
 * one product opens inside another product's boundary is a savepoint, never
 * a `START TRANSACTION` that would commit the outer work.
 *
 * @internal
 */
#[CoversClass(WpdbConnectionAdapter::class)]
#[CoversClass(WpTransactionManager::class)]
final class WpdbSharedTransactionStateTest extends TestCase
{
    #[Test]
    public function aBoundaryOfAnotherAdapterOnTheSameConnectionIsASavepoint(): void
    {
        $wpdb = new wpdb();
        $acme = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'acme_'));
        $other = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'other_'));
        $seen = [];

        $acme->transaction(static function () use ($other, $acme, &$seen): void {
            $other->transaction(static function () use ($other, $acme, &$seen): void {
                $seen[] = [$acme->transactionDepth(), $other->transactionDepth()];

                $acme->transaction(static function () use ($other, &$seen): void {
                    $seen[] = $other->transactionDepth();
                });
            });
        });

        self::assertSame([[2, 2], 3], $seen);
        self::assertSame(0, $other->transactionDepth());
        self::assertSame(
            ['START TRANSACTION', 'SAVEPOINT wp_adapter_sp_0', 'SAVEPOINT wp_adapter_sp_1', 'SAVEPOINT wp_adapter_sp_2', 'RELEASE SAVEPOINT wp_adapter_sp_2', 'RELEASE SAVEPOINT wp_adapter_sp_1', 'RELEASE SAVEPOINT wp_adapter_sp_0', 'COMMIT'],
            $wpdb->sent,
        );
    }

    #[Test]
    public function aGracefulBoundaryOfAnotherProductInsideAnOpenOneRethrows(): void
    {
        $wpdb = new wpdb();
        $acme = new WpTransactionManager(new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'acme_')));
        $other = new WpTransactionManager(new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'other_')));
        $failure = new RuntimeException('other');

        $acme->executeAtomic(static function () use ($other, $failure): void {
            try {
                $other->executeGraceful(static function () use ($failure): never {
                    throw $failure;
                });
                self::fail('The nested graceful boundary of the other product returned the failure.');
            } catch (RuntimeException $runtimeException) {
                self::assertSame($failure, $runtimeException);
            }
        });

        self::assertSame(['START TRANSACTION', 'SAVEPOINT wp_adapter_sp_0', 'SAVEPOINT wp_adapter_sp_1', 'ROLLBACK TO SAVEPOINT wp_adapter_sp_1', 'RELEASE SAVEPOINT wp_adapter_sp_0', 'COMMIT'], $wpdb->sent);
    }

    #[Test]
    public function aTransactionTheServerEndedIsEndedForEveryAdapterOnTheConnection(): void
    {
        $wpdb = new class extends wpdb {
            public function query(string $query): bool|int
            {
                parent::query($query);
                $this->last_error = str_starts_with($query, 'ROLLBACK TO') ? 'SAVEPOINT wp_adapter_sp_1 does not exist' : '';

                return $this->last_error === '' ? 1 : false;
            }
        };
        $acme = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'acme_'));
        $other = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'other_'));

        try {
            $acme->transaction(static function () use ($other): void {
                try {
                    $other->transaction(static function (): never {
                        throw new RuntimeException('deadlock');
                    });
                } catch (WordPressDatabaseException) {
                    // The savepoint is gone: the server ended the transaction.
                }

                try {
                    $other->transaction(static fn (): null => null);
                    self::fail('The other adapter opened a boundary in a transaction the server ended.');
                } catch (WordPressDatabaseException) {
                    // Ended for every adapter on the connection.
                }
            });
            self::fail('The outer boundary committed a transaction the server ended.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('ended by the server', $wordPressDatabaseException->getMessage());
        }

        self::assertSame(0, $acme->transactionDepth());
        self::assertSame(0, $other->transactionDepth());
        // The failed ROLLBACK TO escalates to a full ROLLBACK at once; the
        // outermost boundary rolls back again when it ends.
        self::assertSame(['START TRANSACTION', 'SAVEPOINT wp_adapter_sp_0', 'SAVEPOINT wp_adapter_sp_1', 'ROLLBACK TO SAVEPOINT wp_adapter_sp_1', 'ROLLBACK', 'ROLLBACK'], $wpdb->sent);
    }

    #[Test]
    public function separateConnectionsKeepSeparateTransactions(): void
    {
        $first = new wpdb();
        $second = new wpdb();
        $acme = new WpdbConnectionAdapter($first, new WpTableNames($first, 'acme_'));
        $other = new WpdbConnectionAdapter($second, new WpTableNames($second, 'other_'));

        $acme->transaction(static function () use ($other): void {
            $other->transaction(static fn (): null => null);
        });

        self::assertSame(['START TRANSACTION', 'SAVEPOINT wp_adapter_sp_0', 'RELEASE SAVEPOINT wp_adapter_sp_0', 'COMMIT'], $first->sent);
        self::assertSame(['START TRANSACTION', 'SAVEPOINT wp_adapter_sp_0', 'RELEASE SAVEPOINT wp_adapter_sp_0', 'COMMIT'], $second->sent);
    }
}
