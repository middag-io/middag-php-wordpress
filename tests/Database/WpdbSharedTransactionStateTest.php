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
use Throwable;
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
                if ($this->answers($query, $answer)) {
                    return $answer;
                }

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
    public function theStateHasThisShapeAndOnlyTypesOfPhp(): void
    {
        $wpdb = new wpdb();
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'acme_'), null, 'acme');
        $state = $wpdb->middaglib_transaction_state;
        self::assertInstanceOf(stdClass::class, $state);
        $empty = ['version' => 2, 'by' => 'acme', 'depth' => 0, 'ended' => false, 'session' => null, 'rollbackOnTimeout' => null, 'joined' => false, 'frames' => [], 'works' => [], 'running' => null];
        self::assertSame($empty, array_diff_key((array) $state, ['listeners' => true]));

        $adapter->transaction(static function () use ($state, $adapter): void {
            $adapter->afterCommit(static fn (bool $committed): null => null);
            $adapter->transaction(static function () use ($state): void {
                self::assertSame(2, $state->depth);
                self::assertEquals([(object) ['plugin' => 'acme_', 'failure' => null, 'works' => 0], (object) ['plugin' => 'acme_', 'failure' => null, 'works' => 1]], $state->frames);
            });
        });

        self::assertSame($empty, array_replace(array_diff_key((array) $state, ['listeners' => true]), ['session' => null]));
        self::assertNull($wpdb->middaglib_after_commit ?? null);
        self::assertNull($wpdb->middaglib_transaction_boundaries ?? null);
    }

    #[Test]
    public function aWorkThatChangesTheCountOfTheBoundariesIsNotSaved(): void
    {
        foreach (['depth' => 2, 'frames' => []] as $field => $value) {
            $wpdb = new wpdb();
            $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'acme_'));

            try {
                $adapter->transaction(static function () use ($wpdb, $field, $value): void {
                    $wpdb->middaglib_transaction_state->{$field} = $value;
                });
                self::fail('A boundary was saved with a wrong ' . $field . '.');
            } catch (WordPressDatabaseException) {
                self::assertSame('ROLLBACK', $wpdb->sent[array_key_last($wpdb->sent)]);
                self::assertNotContains('COMMIT', $wpdb->sent);
                self::assertSame(0, $adapter->transactionDepth());
            }
        }
    }

    /**
     * A statement sent past the adapter ended the transaction, so what came
     * before it is saved: who called has to know it.
     */
    #[Test]
    public function aFailureAfterTheServerEndedTheTransactionSaysThatPartMayBeSaved(): void
    {
        $wpdb = new class extends wpdb {
            public function query(string $query): bool|int
            {
                if ($this->answers($query, $answer)) {
                    return $answer;
                }

                $this->sent[] = $query;

                return $query !== 'ROLLBACK TO SAVEPOINT wp_adapter_sp_0';
            }
        };
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'acme_'));

        try {
            $adapter->transaction(static fn (): never => throw new RuntimeException('work'));
            self::fail('The failure did not reach the caller.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertStringContainsString('part of the work may be saved', $wordPressDatabaseException->getMessage());
            $causes = [];

            for ($cause = $wordPressDatabaseException; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                $causes[] = $cause->getMessage();
            }

            self::assertContains('work', $causes, 'the first failure is kept');
        }

        self::assertSame('ROLLBACK', $wpdb->sent[array_key_last($wpdb->sent)]);
        self::assertSame(0, $adapter->transactionDepth());
    }

    /**
     * @param mixed $foreign  the state another copy of this package left on the connection
     * @param int   $depth    what can be said of the boundaries that are open
     * @param bool  $canWrite whether a plain write is sent
     */
    #[Test]
    #[DataProvider('unknownStates')]
    public function besideAStateOfAnotherFormatNothingBreaksTheOther(mixed $foreign, int $depth, bool $canWrite, string $plugin): void
    {
        // Another copy of this package may hold an open transaction on the
        // connection: a START TRANSACTION and a DDL would save its work.
        $wpdb = new wpdb();
        $wpdb->middaglib_transaction_state = $foreign;
        $before = \is_object($foreign) ? clone $foreign : $foreign;
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'acme_'), null, 'acme');

        self::assertSame($depth, $adapter->transactionDepth());

        try {
            $adapter->transaction(static fn (): null => null);
            self::fail('A boundary opened beside a state of another format.');
        } catch (WordPressDatabaseException $wordPressDatabaseException) {
            self::assertSame('The plugin "acme" cannot save together: ' . $plugin . ' keeps the transactions of this site in another format. Update the two plugins to their latest versions.', $wordPressDatabaseException->getMessage());
        }

        foreach (['ALTER TABLE wp_t ADD b INT' => $depth === 0, 'COMMIT' => $depth === 0, 'DELETE FROM wp_t' => $canWrite] as $sql => $sent) {
            $wpdb->sent = [];

            try {
                $adapter->execute($sql);
                self::assertTrue($sent, $sql . ' was sent.');
            } catch (WordPressDatabaseException) {
                self::assertFalse($sent, $sql . ' was refused.');
            }

            self::assertSame($sent ? [$sql] : [], $wpdb->sent);
        }

        // The state of the other is never written nor replaced.
        self::assertSame($foreign, $wpdb->middaglib_transaction_state);
        self::assertEquals($before, $foreign);
    }

    /**
     * @return iterable<string, array{mixed, int, bool, string}>
     */
    public static function unknownStates(): iterable
    {
        $state = static fn (array $fields): stdClass => (object) $fields;

        yield 'a newer version' => [$state(['version' => 3, 'depth' => 2, 'ended' => false, 'by' => 'orders']), 2, true, 'the plugin "orders"'];

        yield 'a newer version with every part of this one' => [$state(['version' => 3, 'by' => 'orders', 'depth' => 1, 'ended' => false, 'session' => null, 'rollbackOnTimeout' => null, 'joined' => false, 'frames' => [(object) ['plugin' => 'orders_', 'failure' => null, 'works' => 0]], 'works' => [], 'running' => null, 'listeners' => []]), 1, true, 'the plugin "orders"'];

        yield 'an older version' => [$state(['version' => 1, 'depth' => 1, 'ended' => false]), 1, true, 'another active plugin'];

        yield 'an older version with nothing open' => [$state(['version' => 1, 'depth' => 0, 'ended' => false]), 0, true, 'another active plugin'];

        yield 'an older version whose last transaction the server ended' => [$state(['version' => 1, 'depth' => 0, 'ended' => true]), 0, true, 'another active plugin'];

        yield 'the server ended the open one' => [$state(['version' => 1, 'depth' => 1, 'ended' => true]), 1, false, 'another active plugin'];

        yield 'no version' => [$state(['depth' => 1, 'ended' => false]), 1, true, 'another active plugin'];

        yield 'this version with a part missing' => [$state(['version' => 2, 'depth' => 1, 'ended' => false, 'by' => 'orders']), 1, true, 'the plugin "orders"'];

        yield 'no depth' => [$state(['version' => 3, 'ended' => false]), 1, false, 'another active plugin'];

        yield 'not a state' => ['x', 1, false, 'another active plugin'];
    }
}
