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

use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Database\WpTransactionManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use wpdb;

/**
 * WP-006 row 21 on a real database: a failed boundary leaves no row of its
 * own, a nested failure rolls back only its savepoint.
 *
 * @internal
 */
#[CoversClass(WpTransactionManager::class)]
final class WpTransactionManagerIntegrationTest extends TestCase
{
    private wpdb $wpdb;

    private WpdbConnectionAdapter $connection;

    protected function setUp(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertInstanceOf(wpdb::class, $wpdb);
        $this->wpdb = $wpdb;
        $this->connection = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'acme_tx_'));
        $this->wpdb->query("CREATE TABLE IF NOT EXISTS {$this->table()} (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, label VARCHAR(20) NOT NULL) ENGINE=InnoDB");
        $this->wpdb->query("DELETE FROM {$this->table()}");
    }

    protected function tearDown(): void
    {
        $this->wpdb->query("DROP TABLE IF EXISTS {$this->table()}");
    }

    #[Test]
    public function aFailedBoundaryLeavesNoRowAndANestedOneOnlyItsOwn(): void
    {
        $manager = new WpTransactionManager($this->connection);
        $failure = new RuntimeException('stop');

        $returned = $manager->executeGraceful(function () use ($failure): never {
            $this->connection->insert('items', ['label' => 'graceful']);

            throw $failure;
        });
        self::assertSame($failure, $returned);

        try {
            $manager->executeAtomic(function () use ($failure): never {
                $this->connection->insert('items', ['label' => 'atomic']);

                throw $failure;
            });
            self::fail('The atomic failure was not rethrown.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        self::assertSame([], $this->labels());

        $manager->executeAtomic(function () use ($manager, $failure): void {
            $this->connection->insert('items', ['label' => 'outer']);

            try {
                $manager->executeGraceful(function () use ($failure): never {
                    $this->connection->insert('items', ['label' => 'nested']);

                    throw $failure;
                });
                self::fail('The nested graceful boundary returned the failure.');
            } catch (RuntimeException $runtimeException) {
                // The nested graceful boundary rethrows; the outer one goes on.
                self::assertSame($failure, $runtimeException);
            }
        });

        self::assertSame(['outer'], $this->labels());
    }

    #[Test]
    public function anInnerFailureIsUndoneAloneAndTheOuterBoundaryDecides(): void
    {
        $manager = new WpTransactionManager($this->connection);

        $manager->executeAtomic(function () use ($manager): void {
            $this->connection->insert('items', ['label' => 'row 1']);

            try {
                $manager->executeAtomic(function (): never {
                    $this->connection->insert('items', ['label' => 'row 2']);

                    throw new RuntimeException('inner');
                });
            } catch (RuntimeException) {
                // The outer boundary is not doomed: it goes on and commits.
            }

            self::assertSame(1, $this->rowCount(), 'The inner rollback undid more than its own work.');
        });

        self::assertSame(0, $this->connection->transactionDepth());
        self::assertSame(1, $this->rowCount());
        self::assertSame(['row 1'], $this->labels());
    }

    #[Test]
    public function anOuterFailureAfterASuccessfulInnerRollsBackBoth(): void
    {
        $manager = new WpTransactionManager($this->connection);
        $failure = new RuntimeException('outer');

        $returned = $manager->executeGraceful(function () use ($manager, $failure): never {
            $this->connection->insert('items', ['label' => 'row 1']);
            $manager->executeAtomic(fn (): int => $this->connection->insert('items', ['label' => 'row 2']));

            throw $failure;
        });

        self::assertSame($failure, $returned);
        self::assertSame(0, $this->rowCount());
    }

    private function rowCount(): int
    {
        return (int) $this->wpdb->get_var("SELECT COUNT(*) FROM {$this->table()}");
    }

    private function table(): string
    {
        return $this->wpdb->prefix . 'acme_tx_items';
    }

    /**
     * @return list<string>
     */
    private function labels(): array
    {
        return array_map('strval', $this->wpdb->get_col("SELECT label FROM {$this->table()} ORDER BY id"));
    }
}
