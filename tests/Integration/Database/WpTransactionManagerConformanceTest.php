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

use Closure;
use Middag\Framework\Database\Conformance\TransactionManagerConformanceTestCase;
use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Database\WpTransactionManager;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use wpdb;

/**
 * The transaction manager kit of the framework, on the server of a real
 * WordPress.
 *
 * @internal
 */
final class WpTransactionManagerConformanceTest extends TransactionManagerConformanceTestCase
{
    private const string TABLE = 'kit_after_commit';

    private WpdbConnectionAdapter $connection;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertInstanceOf(wpdb::class, $wpdb);
        $this->connection = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));
        $this->connection->execute('DROP TABLE IF EXISTS ' . $this->table());
        $this->connection->execute('CREATE TABLE ' . $this->table() . ' (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(60) NOT NULL) ENGINE=InnoDB');
    }

    protected function tearDown(): void
    {
        $this->connection->execute('DROP TABLE IF EXISTS ' . $this->table());
    }

    protected function createManager(): TransactionManagerInterface
    {
        $this->logger = new RecordingLogger();

        return new WpTransactionManager($this->connection, $this->logger);
    }

    protected function loggedFailures(): int
    {
        return \count($this->logger->lines('error'));
    }

    protected function save(string $name): void
    {
        $this->connection->insert(self::TABLE, ['name' => $name]);
    }

    protected function saved(): array
    {
        return array_map(static fn (array $row): string => (string) $row['name'], $this->connection->fetchAll('SELECT name FROM ' . $this->table() . ' ORDER BY id'));
    }

    protected function inATransactionOfTheConnection(callable $operation): void
    {
        $this->connection->transaction(static fn () => $operation());
    }

    /**
     * MySQL does not tell a connection that a transaction was opened straight
     * through `$wpdb`, so the manager cannot see one (WP-006, row 21).
     */
    protected function openATransactionOutside(): ?Closure
    {
        return null;
    }

    private function table(): string
    {
        return $this->connection->dialect()->table(self::TABLE);
    }
}
