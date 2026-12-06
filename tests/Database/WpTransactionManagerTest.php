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

use LogicException;
use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Database\WpTransactionManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use wpdb;

/**
 * WP-006 row 21: the transaction boundaries over the `$wpdb` adapter.
 *
 * @internal
 */
#[CoversClass(WpTransactionManager::class)]
final class WpTransactionManagerTest extends TestCase
{
    private wpdb $wpdb;

    private WpdbConnectionAdapter $connection;

    private WpTransactionManager $manager;

    protected function setUp(): void
    {
        $this->wpdb = new wpdb();
        $this->connection = new WpdbConnectionAdapter($this->wpdb, new WpTableNames($this->wpdb, ''));
        $this->manager = new WpTransactionManager($this->connection);
    }

    #[Test]
    public function executeAtomicRollsBackAndRethrows(): void
    {
        self::assertInstanceOf(TransactionManagerInterface::class, $this->manager);
        self::assertSame('done', $this->manager->executeAtomic(static fn (): string => 'done'));
        self::assertSame(['START TRANSACTION', 'COMMIT'], $this->wpdb->sent);

        $this->wpdb->sent = [];
        $failure = new RuntimeException('atomic');

        try {
            $this->manager->executeAtomic(static function () use ($failure): never {
                throw $failure;
            });
            self::fail('The failure was not rethrown.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame($failure, $runtimeException);
        }

        self::assertSame(['START TRANSACTION', 'ROLLBACK'], $this->wpdb->sent);
        self::assertSame(0, $this->connection->transactionDepth());
    }

    #[Test]
    public function executeGracefulReturnsAtDepthZeroAndRethrowsWhenNested(): void
    {
        $failure = new RuntimeException('graceful');
        $thrower = static function () use ($failure): never {
            throw $failure;
        };

        // At depth 0 the failure is rolled back and returned.
        self::assertSame($failure, $this->manager->executeGraceful($thrower));
        self::assertSame(['START TRANSACTION', 'ROLLBACK'], $this->wpdb->sent);
        self::assertSame(7, $this->manager->executeGraceful(static fn (): int => 7));

        // Nested, it is rethrown after its savepoint is rolled back, and the
        // outer boundary decides.
        $this->wpdb->sent = [];
        $outer = $this->manager->executeGraceful(function () use ($thrower): string {
            try {
                $this->manager->executeGraceful($thrower);
            } catch (Throwable $throwable) {
                throw new LogicException('outer saw: ' . $throwable->getMessage(), 0, $throwable);
            }

            return 'unreachable';
        });

        self::assertInstanceOf(LogicException::class, $outer);
        self::assertSame('outer saw: graceful', $outer->getMessage());
        self::assertSame(['START TRANSACTION', 'SAVEPOINT wp_adapter_sp_1', 'ROLLBACK TO SAVEPOINT wp_adapter_sp_1', 'ROLLBACK'], $this->wpdb->sent);
        self::assertSame(0, $this->connection->transactionDepth());
    }
}
