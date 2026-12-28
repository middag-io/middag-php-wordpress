<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Database;

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Integration\Database\Fixture\AcmeTransactionKernel;
use Middag\WordPress\Tests\Integration\Database\Fixture\OtherTransactionKernel;
use mysqli;
use mysqli_result;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use wpdb;

/**
 * Two plugins booted in one request, as WP-011 supports, each with the
 * transaction manager its own container binds over the one global `$wpdb`:
 * a boundary of the second plugin inside one of the first is a savepoint,
 * so the first plugin's boundary decides for both. Rows are counted on the
 * shared connection and, before the outer commit, on a second connection.
 *
 * @internal
 */
final class TwoPluginsOneTransactionTest extends TestCase
{
    private const string HOOK = 'tx_it_order_paid';

    private wpdb $wpdb;

    protected function setUp(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertInstanceOf(wpdb::class, $wpdb);
        $this->wpdb = $wpdb;
        $this->wpdb->query("CREATE TABLE IF NOT EXISTS {$this->table()} (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, label VARCHAR(20) NOT NULL) ENGINE=InnoDB");
        $this->wpdb->query("DELETE FROM {$this->table()}");
        WpKernel::resetAll();
        AcmeTransactionKernel::init();
        OtherTransactionKernel::init();
    }

    protected function tearDown(): void
    {
        remove_all_actions(self::HOOK);
        WpKernel::resetAll();
        $this->wpdb->query("DROP TABLE IF EXISTS {$this->table()}");
    }

    #[Test]
    public function eachPluginHasItsOwnManagerOverTheSameConnection(): void
    {
        self::assertNotSame(AcmeTransactionKernel::get(TransactionManagerInterface::class), OtherTransactionKernel::get(TransactionManagerInterface::class));
        self::assertNotSame(AcmeTransactionKernel::get(ConnectionAdapterInterface::class), OtherTransactionKernel::get(ConnectionAdapterInterface::class));
    }

    #[Test]
    public function theOtherPluginFailsAndTheFirstCommitsOnlyItsOwnRows(): void
    {
        $this->listen(static function (): never {
            throw new RuntimeException('other');
        });
        $seenOutside = null;

        $this->manager(AcmeTransactionKernel::class)->executeAtomic(function () use (&$seenOutside): void {
            $this->write(AcmeTransactionKernel::class, 'acme 1');

            try {
                do_action(self::HOOK);
                self::fail('The other plugin failure was not rethrown.');
            } catch (RuntimeException) {
                // The other plugin's savepoint undid its own row alone.
            }

            $this->write(AcmeTransactionKernel::class, 'acme 2');
            $seenOutside = $this->countOnASecondConnection();
        });

        self::assertSame(0, $seenOutside, 'Work of the first plugin was committed before its boundary ended.');
        self::assertSame(['acme 1', 'acme 2'], $this->labels());
    }

    /**
     * The code of the first plugin runs inside the boundary of the other one, as
     * in a hook, and the database refuses a statement of the first.
     */
    #[Test]
    public function aStatementRefusedInsideTheBoundaryOfTheOtherEndsOnlyTheOneOfItsPlugin(): void
    {
        $suppressed = $this->wpdb->suppress_errors(true);
        $failure = null;
        $this->listen(function () use (&$failure): void {
            try {
                AcmeTransactionKernel::get(ConnectionAdapterInterface::class)->execute("INSERT INTO {$this->table()} (nope) VALUES (1)");
            } catch (MiddagPersistenceException $exception) {
                $failure = $exception;
            }
        });

        try {
            $returned = $this->manager(AcmeTransactionKernel::class)->executeGraceful(function (): string {
                $this->write(AcmeTransactionKernel::class, 'acme 1');
                do_action(self::HOOK);

                return 'done';
            });
        } finally {
            $this->wpdb->suppress_errors($suppressed);
        }

        self::assertInstanceOf(MiddagPersistenceException::class, $failure);
        self::assertSame($failure, $returned);
        self::assertSame([], $this->labels());

        // The other plugin around: its rows stay.
        $this->manager(OtherTransactionKernel::class)->executeAtomic(function (): void {
            $this->write(OtherTransactionKernel::class, 'other 2');

            $this->wpdb->suppress_errors(true);

            try {
                AcmeTransactionKernel::get(ConnectionAdapterInterface::class)->execute("INSERT INTO {$this->table()} (nope) VALUES (1)");
            } catch (MiddagPersistenceException) {
                // Of the first plugin, which has no boundary here.
            } finally {
                $this->wpdb->suppress_errors(false);
            }
        });
        self::assertSame(['other 2'], $this->labels());
    }

    #[Test]
    public function theFirstPluginFailsAfterTheOtherSucceededAndNothingStays(): void
    {
        $this->listen(null);
        $failure = new RuntimeException('acme');

        $returned = $this->manager(AcmeTransactionKernel::class)->executeGraceful(function () use ($failure): never {
            $this->write(AcmeTransactionKernel::class, 'acme 1');
            do_action(self::HOOK);
            $this->write(AcmeTransactionKernel::class, 'acme 2');

            throw $failure;
        });

        self::assertSame($failure, $returned);
        self::assertSame(0, $this->rowCount(), 'A row of either plugin stayed after the outer rollback.');
        self::assertSame(0, $this->countOnASecondConnection());
    }

    #[Test]
    public function theWorkOfBothPluginsRunsWhenTheRowsAreSeenByEverybody(): void
    {
        $seen = [];
        $this->listen(function () use (&$seen): void {
            $this->manager(OtherTransactionKernel::class)->afterCommit(function () use (&$seen): void {
                $seen[] = $this->countOnASecondConnection();
            });
        });

        $this->manager(AcmeTransactionKernel::class)->executeAtomic(function () use (&$seen): void {
            $this->write(AcmeTransactionKernel::class, 'acme');
            do_action(self::HOOK);
            $this->manager(AcmeTransactionKernel::class)->afterCommit(function () use (&$seen): void {
                $seen[] = $this->countOnASecondConnection();
            });
            self::assertSame([], $seen);
            self::assertSame(0, $this->countOnASecondConnection());
        });

        self::assertSame([2, 2], $seen, 'each work ran after the commit of the outermost boundary');
    }

    #[Test]
    public function theOtherPluginSucceedsAndCommitsWithTheFirst(): void
    {
        $this->listen(null);

        $this->manager(AcmeTransactionKernel::class)->executeAtomic(function (): void {
            $this->write(AcmeTransactionKernel::class, 'acme 1');
            do_action(self::HOOK);
            self::assertSame(0, $this->countOnASecondConnection(), 'The other plugin committed before the outer boundary ended.');
        });

        self::assertSame(['acme 1', 'other 1'], $this->labels());
    }

    /**
     * The other plugin listens to the hook in its own atomic boundary,
     * writes a row, then runs `$then`.
     */
    private function listen(?callable $then): void
    {
        add_action(self::HOOK, function () use ($then): void {
            $this->manager(OtherTransactionKernel::class)->executeAtomic(function () use ($then): void {
                $this->write(OtherTransactionKernel::class, 'other 1');

                if ($then !== null) {
                    $then();
                }
            });
        });
    }

    /**
     * @param class-string<WpKernel> $kernel
     */
    private function manager(string $kernel): TransactionManagerInterface
    {
        $manager = $kernel::get(TransactionManagerInterface::class);
        self::assertInstanceOf(TransactionManagerInterface::class, $manager);

        return $manager;
    }

    /**
     * @param class-string<WpKernel> $kernel
     */
    private function write(string $kernel, string $label): void
    {
        $connection = $kernel::get(ConnectionAdapterInterface::class);
        self::assertInstanceOf(ConnectionAdapterInterface::class, $connection);
        $connection->execute("INSERT INTO {$this->table()} (label) VALUES (?)", [$label]);
    }

    /**
     * The committed rows, read on a connection of its own.
     */
    private function countOnASecondConnection(): int
    {
        // mysqli, not a second wpdb, which would leave its own placeholder
        // filter on the `query` hook.
        [$host, $port] = array_pad(explode(':', DB_HOST, 2), 2, '3306');
        $second = mysqli_init();
        self::assertInstanceOf(mysqli::class, $second);
        self::assertTrue($second->real_connect($host, DB_USER, DB_PASSWORD, DB_NAME, (int) $port));

        try {
            $result = $second->query("SELECT COUNT(*) FROM {$this->table()}");
            self::assertInstanceOf(mysqli_result::class, $result);

            return (int) ($result->fetch_row()[0] ?? -1);
        } finally {
            $second->close();
        }
    }

    private function rowCount(): int
    {
        return (int) $this->wpdb->get_var("SELECT COUNT(*) FROM {$this->table()}");
    }

    private function table(): string
    {
        return $this->wpdb->prefix . 'tx_it_shared';
    }

    /**
     * @return list<string>
     */
    private function labels(): array
    {
        return array_map('strval', $this->wpdb->get_col("SELECT label FROM {$this->table()} ORDER BY id"));
    }
}
