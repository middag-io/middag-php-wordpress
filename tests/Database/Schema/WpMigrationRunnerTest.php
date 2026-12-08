<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Database\Schema;

use Middag\Framework\Database\Schema\MigrationRunner;
use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\WordPress\Database\Schema\WpDbDeltaSchemaBuilderAdapter;
use Middag\WordPress\Database\Schema\WpMigrationRunner;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Persistence\VersionTracker;
use Middag\WordPress\Tests\Database\Schema\Fixtures\OwnersSchema;
use Middag\WordPress\Tests\Database\Schema\Fixtures\WidgetsSchema;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(WpMigrationRunner::class)]
final class WpMigrationRunnerTest extends TestCase
{
    private FakeSchemaWpdb $wpdb;

    private WpMigrationRunner $runner;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 2) . '/stubs/wp-schema-stubs.php';

        $GLOBALS['__wp_test_options'] = [];
        $GLOBALS['__wp_test_dbdelta'] = [];
        $GLOBALS['__wp_test_dbdelta_messages'] = [];

        $this->wpdb = new FakeSchemaWpdb();
        $builder = (new SchemaBuilder())->loadFromClasses([WidgetsSchema::class, OwnersSchema::class]);
        $adapter = new WpDbDeltaSchemaBuilderAdapter($this->wpdb, new WpTableNames($this->wpdb, 'acme_'), $builder);
        $this->runner = WpMigrationRunner::make($builder, $adapter, new VersionTracker('acme_schema_version'));
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_option_autoload'], $GLOBALS['__wp_test_dbdelta'], $GLOBALS['__wp_test_dbdelta_messages']);
    }

    #[Test]
    public function installsAndUpgradesThroughTheAdapter(): void
    {
        self::assertInstanceOf(MigrationRunner::class, $this->runner);

        // Install creates every missing table.
        $this->runner->install();
        self::assertSame(['wp_acme_widgets', 'wp_acme_owners'], $this->appliedTables());

        // Install is idempotent: with the tables present nothing runs.
        $GLOBALS['__wp_test_dbdelta'] = [];
        $this->wpdb->tables = [
            'wp_acme_widgets' => ['columns' => ['id', 'title', 'quantity', 'notes'], 'indexes' => ['PRIMARY' => ['id'], 'owner' => ['owner_id'], 'title_idx' => ['title'], 'quantity_uniq' => ['quantity', 'title']]],
            'wp_acme_owners' => ['columns' => ['id', 'name'], 'indexes' => ['PRIMARY' => ['id']]],
        ];
        $this->runner->install();
        $this->runner->upgrade(1);
        self::assertSame([], $this->executedCalls());

        // Upgrade is additive: a missing column and a missing index are added, nothing is dropped.
        $this->wpdb->tables['wp_acme_widgets']['columns'] = ['id', 'title', 'quantity'];
        unset($this->wpdb->tables['wp_acme_widgets']['indexes']['title_idx']);
        $this->runner->upgrade(1);
        self::assertSame(['wp_acme_widgets', 'wp_acme_widgets'], $this->appliedTables());

        // The tracker stores the version.
        self::assertSame(0, $this->runner->getInstalledVersion());
        $this->runner->setInstalledVersion(3);
        self::assertSame(3, $this->runner->getInstalledVersion());
        self::assertTrue($GLOBALS['__wp_test_option_autoload']['acme_schema_version']);
    }

    #[Test]
    public function anUpgradeThatOnlyChangesAnExistingColumnThrowsAndAppliesNothing(): void
    {
        $this->givenEveryTableIsUpToDate();
        $GLOBALS['__wp_test_dbdelta_messages'] = ['Changed type of wp_acme_widgets.quantity from int to bigint'];

        try {
            $this->runner->upgrade(1);
            self::fail('A changed column type was skipped.');
        } catch (MiddagPersistenceException $middagPersistenceException) {
            self::assertStringContainsString('wp_acme_widgets', $middagPersistenceException->getMessage());
            self::assertStringContainsString('quantity', $middagPersistenceException->getMessage());
        }

        self::assertSame([], $this->executedCalls());
        self::assertNotSame([], $GLOBALS['__wp_test_dbdelta'], 'The check reads the declaration through a dry dbDelta() run.');
    }

    #[Test]
    public function aChangedDefaultAloneThrowsToo(): void
    {
        $this->givenEveryTableIsUpToDate();
        $GLOBALS['__wp_test_dbdelta_messages'] = ['Changed default value of wp_acme_widgets.quantity from 0 to 1'];

        $this->expectException(MiddagPersistenceException::class);
        $this->runner->upgrade(1);
    }

    #[Test]
    public function anInstallOverATableWhoseColumnChangedThrowsBeforeCreatingTheMissingOnes(): void
    {
        $this->wpdb->tables = [
            'wp_acme_widgets' => ['columns' => ['id', 'title', 'quantity', 'notes'], 'indexes' => ['PRIMARY' => ['id']]],
        ];
        $GLOBALS['__wp_test_dbdelta_messages'] = ['Changed type of wp_acme_widgets.title from varchar(191) to varchar(64)'];

        try {
            $this->runner->install();
            self::fail('A changed column type was skipped.');
        } catch (MiddagPersistenceException) {
        }

        self::assertSame([], $this->executedCalls());
    }

    #[Test]
    public function aWidthOnlyDifferenceIsNotAChange(): void
    {
        $this->givenEveryTableIsUpToDate();
        $GLOBALS['__wp_test_dbdelta_messages'] = ['Changed type of wp_acme_widgets.id from bigint(20) unsigned to bigint unsigned'];

        $this->runner->upgrade(1);

        self::assertSame([], $this->executedCalls());
    }

    #[Test]
    public function theLockOptionFollowsTheVersionOption(): void
    {
        self::assertSame('acme_schema_version_lock', $this->runner->lockOptionName());
    }

    private function givenEveryTableIsUpToDate(): void
    {
        $this->wpdb->tables = [
            'wp_acme_widgets' => ['columns' => ['id', 'title', 'quantity', 'notes'], 'indexes' => ['PRIMARY' => ['id'], 'owner' => ['owner_id'], 'title_idx' => ['title'], 'quantity_uniq' => ['quantity', 'title']]],
            'wp_acme_owners' => ['columns' => ['id', 'name'], 'indexes' => ['PRIMARY' => ['id']]],
        ];
    }

    /**
     * @return list<array{sql: array<string>|string, execute: bool}>
     */
    private function executedCalls(): array
    {
        return array_values(array_filter($GLOBALS['__wp_test_dbdelta'], static fn (array $call): bool => $call['execute']));
    }

    /**
     * @return list<string>
     */
    private function appliedTables(): array
    {
        $tables = [];
        foreach ($GLOBALS['__wp_test_dbdelta'] as $call) {
            if ($call['execute'] && preg_match('/^CREATE TABLE (\S+)/', $call['sql'], $m) === 1) {
                $tables[] = $m[1];
            }
        }

        return $tables;
    }
}
