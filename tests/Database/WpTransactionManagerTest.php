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
use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Database\WpTransactionManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;
use wpdb;

/**
 * WP-006 row 21: the transaction boundaries over the `$wpdb` adapter.
 *
 * @internal
 */
final class WpTransactionManagerTest extends TestCase
{
    private wpdb $wpdb;

    private WpdbConnectionAdapter $connection;

    private WpTransactionManager $manager;

    protected function setUp(): void
    {
        $this->wpdb = new wpdb();
        $this->connection = new WpdbConnectionAdapter($this->wpdb, new WpTableNames($this->wpdb, ''));
        $this->manager = new WpTransactionManager($this->connection, new NullLogger());
    }

    #[Test]
    public function executeAtomicRollsBackAndRethrows(): void
    {
        self::assertInstanceOf(TransactionManagerInterface::class, $this->manager);
        self::assertSame('done', $this->manager->executeAtomic(static fn (): string => 'done'));
        self::assertSame(['START TRANSACTION', 'SAVEPOINT wp_adapter_sp_0', 'RELEASE SAVEPOINT wp_adapter_sp_0', 'COMMIT'], $this->wpdb->sent);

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

        self::assertSame(['START TRANSACTION', 'SAVEPOINT wp_adapter_sp_0', 'ROLLBACK TO SAVEPOINT wp_adapter_sp_0', 'ROLLBACK'], $this->wpdb->sent);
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
        self::assertSame(['START TRANSACTION', 'SAVEPOINT wp_adapter_sp_0', 'ROLLBACK TO SAVEPOINT wp_adapter_sp_0', 'ROLLBACK'], $this->wpdb->sent);
        self::assertSame(7, $this->manager->executeGraceful(static fn (): int => 7));

        // Nested, it is rethrown after its savepoint is rolled back, and what
        // the outer work throws by itself reaches the caller as it is.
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
        self::assertSame($failure, $outer->getPrevious());
        self::assertSame(['START TRANSACTION', 'SAVEPOINT wp_adapter_sp_0', 'SAVEPOINT wp_adapter_sp_1', 'ROLLBACK TO SAVEPOINT wp_adapter_sp_1', 'ROLLBACK TO SAVEPOINT wp_adapter_sp_0', 'ROLLBACK'], $this->wpdb->sent);
        self::assertSame(0, $this->connection->transactionDepth());
    }

    #[Test]
    public function executeGracefulRefusesAnOperationThatReturnsAThrowable(): void
    {
        $value = new RuntimeException('a value, not a failure');
        $operation = static fn (): RuntimeException => $value;

        // At depth 0 the work is rolled back and the refusal is returned, so
        // a returned Throwable always means a rolled-back failure.
        $returned = $this->manager->executeGraceful($operation);
        self::assertInstanceOf(LogicException::class, $returned);
        self::assertSame($value, $returned->getPrevious());
        self::assertSame(['START TRANSACTION', 'SAVEPOINT wp_adapter_sp_0', 'ROLLBACK TO SAVEPOINT wp_adapter_sp_0', 'ROLLBACK'], $this->wpdb->sent);

        // Nested, the refusal is rethrown after its savepoint is rolled back,
        // and it ends the outer boundary although the code caught it.
        $this->wpdb->sent = [];
        $refusal = null;
        $outer = $this->manager->executeGraceful(function () use ($operation, &$refusal): void {
            try {
                $this->manager->executeGraceful($operation);
            } catch (LogicException $logicException) {
                $refusal = $logicException;
            }
        });

        self::assertInstanceOf(LogicException::class, $refusal);
        self::assertStringContainsString('returned a Throwable', $refusal->getMessage());
        self::assertSame($refusal, $outer);
        self::assertSame(['START TRANSACTION', 'SAVEPOINT wp_adapter_sp_0', 'SAVEPOINT wp_adapter_sp_1', 'ROLLBACK TO SAVEPOINT wp_adapter_sp_1', 'ROLLBACK TO SAVEPOINT wp_adapter_sp_0', 'ROLLBACK'], $this->wpdb->sent);
    }
}
