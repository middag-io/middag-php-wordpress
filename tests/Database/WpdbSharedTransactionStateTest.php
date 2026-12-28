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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use stdClass;
use wpdb;

/**
 * Two plugins on one site each build their own adapter over the one global
 * `$wpdb`: the transaction state belongs to the connection, so a boundary
 * one plugin opens inside another plugin's boundary is a savepoint, never
 * a `START TRANSACTION` that would commit the outer work.
 *
 * @internal
 */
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
    public function aGracefulBoundaryOfAnotherPluginInsideAnOpenOneRethrows(): void
    {
        $wpdb = new wpdb();
        $acme = new WpTransactionManager(new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'acme_')), new NullLogger());
        $other = new WpTransactionManager(new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'other_')), new NullLogger());
        $failure = new RuntimeException('other');

        $acme->executeAtomic(static function () use ($other, $failure): void {
            try {
                $other->executeGraceful(static function () use ($failure): never {
                    throw $failure;
                });
                self::fail('The nested graceful boundary of the other plugin returned the failure.');
            } catch (RuntimeException $runtimeException) {
                self::assertSame($failure, $runtimeException);
            }
        });

        self::assertSame(['START TRANSACTION', 'SAVEPOINT wp_adapter_sp_0', 'SAVEPOINT wp_adapter_sp_1', 'ROLLBACK TO SAVEPOINT wp_adapter_sp_1', 'RELEASE SAVEPOINT wp_adapter_sp_0', 'COMMIT'], $wpdb->sent);
    }

    #[Test]
    public function aFailureInsideTheOtherPluginEndsTheTransactionOfThePluginThatFailed(): void
    {
        $wpdb = new wpdb();
        $acme = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'acme_'));
        $other = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'other_'));
        $failure = new RuntimeException('acme');
        $thrown = null;
        $otherEnded = false;

        try {
            $acme->transaction(static function () use ($acme, $other, $failure, &$otherEnded): void {
                $other->transaction(static function () use ($acme, $failure): void {
                    try {
                        $acme->transaction(static function () use ($failure): never {
                            throw $failure;
                        });
                    } catch (RuntimeException) {
                    }
                });
                $otherEnded = true;
            });
        } catch (RuntimeException $runtimeException) {
            $thrown = $runtimeException;
        }

        self::assertTrue($otherEnded, 'The boundary of the other plugin is not ended by a failure that is not its own.');
        self::assertSame($failure, $thrown);
        self::assertSame('ROLLBACK', $wpdb->sent[array_key_last($wpdb->sent)]);

        // The next transaction on the connection has nothing of this one.
        $wpdb->sent = [];
        $acme->transaction(static fn (): null => null);
        self::assertSame('COMMIT', $wpdb->sent[array_key_last($wpdb->sent)]);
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

    #[Test]
    public function theStateCarriesItsVersion(): void
    {
        $wpdb = new wpdb();
        new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'acme_'));

        $state = $wpdb->middaglib_transaction_state ?? null;
        self::assertInstanceOf(stdClass::class, $state);
        self::assertSame(1, $state->version ?? null);
        self::assertSame(0, $state->depth ?? null);
        self::assertFalse($state->ended ?? null);
    }

    /**
     * @param mixed $foreign the state another copy of this package left on the connection
     */
    #[Test]
    #[DataProvider('unknownStates')]
    public function aStateOfAnUnknownVersionFailsClosed(mixed $foreign): void
    {
        // Another copy of this package, of another state version, may hold
        // an open transaction on the connection: replacing its state would
        // let a START TRANSACTION commit its work, so no boundary opens.
        $wpdb = new wpdb();
        $wpdb->middaglib_transaction_state = $foreign;

        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'acme_'));

        try {
            $adapter->transaction(static fn (): null => null);
            self::fail('A boundary opened over a transaction state of an unknown version.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('unknown version', $wordPressDatabaseException->getMessage());
        }

        // The foreign state is neither read nor replaced.
        self::assertSame(0, $adapter->transactionDepth());
        self::assertSame([], $wpdb->sent);
        self::assertSame($foreign, $wpdb->middaglib_transaction_state);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unknownStates(): iterable
    {
        $newer = new stdClass();
        $newer->version = 2;
        $newer->depth = 1;
        $newer->ended = false;

        yield 'a newer version' => [$newer];

        $unversioned = new stdClass();
        $unversioned->depth = 1;
        $unversioned->ended = false;

        yield 'no version' => [$unversioned];

        yield 'not a state' => ['x'];
    }
}
