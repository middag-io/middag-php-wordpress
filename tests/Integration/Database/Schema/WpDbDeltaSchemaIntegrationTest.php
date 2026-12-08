<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Database\Schema;

use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\WordPress\Database\Schema\WpDbDeltaSchemaBuilderAdapter;
use Middag\WordPress\Database\Schema\WpMigrationRunner;
use Middag\WordPress\Database\Schema\WpSchemaSqlRenderer;
use Middag\WordPress\Database\Schema\WpSchemaUpgrader;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Persistence\VersionTracker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * The schema renderer and the dbDelta() adapter against a real database: two
 * tables are created, a new column enters without losing data, and a type
 * change is refused with nothing run.
 *
 * @internal
 */
#[CoversClass(WpSchemaSqlRenderer::class)]
#[CoversClass(WpDbDeltaSchemaBuilderAdapter::class)]
#[CoversClass(WpMigrationRunner::class)]
#[CoversClass(WpSchemaUpgrader::class)]
final class WpDbDeltaSchemaIntegrationTest extends TestCase
{
    private wpdb $wpdb;

    private WpTableNames $tables;

    protected function setUp(): void
    {
        parent::setUp();

        $wpdb = $GLOBALS['wpdb'];
        self::assertInstanceOf(wpdb::class, $wpdb);

        $this->wpdb = $wpdb;
        $this->tables = new WpTableNames($wpdb, 'middaglib_it_');
        $this->dropTables();
        delete_option('middaglib_it_schema_version');
    }

    protected function tearDown(): void
    {
        $this->dropTables();
        delete_option('middaglib_it_schema_version');
        parent::tearDown();
    }

    #[Test]
    public function createsTwoTablesAddsAColumnWithoutLosingDataAndRefusesATypeChange(): void
    {
        $builder = $this->builder();
        $adapter = new WpDbDeltaSchemaBuilderAdapter($this->wpdb, $this->tables, $builder);
        $runner = WpMigrationRunner::make($builder, $adapter, new VersionTracker('middaglib_it_schema_version'));

        // install(): both tables are created.
        $runner->install();
        self::assertTrue($adapter->tableExists('widgets'));
        self::assertTrue($adapter->tableExists('owners'));
        self::assertTrue($adapter->columnExists('widgets', 'title'));
        self::assertTrue($adapter->indexExistsOnColumns('widgets', ['title']));

        // install() is idempotent, and so is a second dbDelta() of the same statement.
        $runner->install();
        $adapter->createTable($this->descriptor('widgets'));

        $connection = new WpdbConnectionAdapter($this->wpdb, $this->tables);
        $id = $connection->insert('widgets', ['title' => 'kept', 'quantity' => 4]);

        // A new column enters through dbDelta(), and the row survives.
        $extended = $this->descriptor('widgets');
        $extended['columns'][] = ['name' => 'weight', 'type' => 'int', 'notnull' => false];
        $upgraded = (new SchemaBuilder())->register($extended)->register($this->descriptor('owners'));
        $upgrade = WpMigrationRunner::make(
            $upgraded,
            new WpDbDeltaSchemaBuilderAdapter($this->wpdb, $this->tables, $upgraded),
            new VersionTracker('middaglib_it_schema_version'),
        );
        $upgrade->upgrade(1);

        self::assertTrue($adapter->columnExists('widgets', 'weight'));
        self::assertSame('kept', $connection->find('widgets', ['id' => $id])['title'] ?? null);

        // A type change throws, names the column and runs nothing.
        $changed = $this->descriptor('widgets');
        $changed['columns'][1]['type'] = 'bigint';
        unset($changed['columns'][1]['length']);
        $changing = (new SchemaBuilder())->register($changed);
        $before = $this->columnType('title');

        try {
            (new WpDbDeltaSchemaBuilderAdapter($this->wpdb, $this->tables, $changing))->createTable($changed);
            self::fail('A type change must be refused.');
        } catch (MiddagPersistenceException $middagPersistenceException) {
            self::assertStringContainsString('title', $middagPersistenceException->getMessage());
        }

        self::assertSame($before, $this->columnType('title'));
        self::assertSame('kept', $connection->find('widgets', ['id' => $id])['title'] ?? null);
    }

    #[Test]
    public function anUpgradeThatOnlyChangesAColumnFailsAndKeepsTheVersion(): void
    {
        $builder = $this->builder();
        WpMigrationRunner::make($builder, new WpDbDeltaSchemaBuilderAdapter($this->wpdb, $this->tables, $builder), new VersionTracker('middaglib_it_schema_version'))->install();
        update_option('middaglib_it_schema_version', 1);
        $before = $this->columnType('title');

        foreach (['type' => ['title', 'bigint'], 'default' => ['quantity', 5]] as $change => [$column, $value]) {
            $changed = $this->descriptor('widgets');

            foreach ($changed['columns'] as $i => $declared) {
                if ($declared['name'] === $column) {
                    if ($change === 'type') {
                        $changed['columns'][$i]['type'] = $value;
                        unset($changed['columns'][$i]['length']);
                    } else {
                        $changed['columns'][$i]['default'] = $value;
                    }
                }
            }

            $changing = (new SchemaBuilder())->register($changed)->register($this->descriptor('owners'));
            $upgrader = new WpSchemaUpgrader(
                WpMigrationRunner::make($changing, new WpDbDeltaSchemaBuilderAdapter($this->wpdb, $this->tables, $changing), new VersionTracker('middaglib_it_schema_version')),
                2,
            );

            try {
                $upgrader->run();
                self::fail(sprintf('A %s change of an existing column alone was skipped.', $change));
            } catch (MiddagPersistenceException $middagPersistenceException) {
                self::assertStringContainsString($column, $middagPersistenceException->getMessage());
            }

            self::assertSame(1, (int) get_option('middaglib_it_schema_version'), $change);
            self::assertTrue($upgrader->isBehind(), $change);
        }

        self::assertSame($before, $this->columnType('title'));
    }

    private function builder(): SchemaBuilder
    {
        return (new SchemaBuilder())->register($this->descriptor('widgets'))->register($this->descriptor('owners'));
    }

    /**
     * @return array<string, mixed>
     */
    private function descriptor(string $name): array
    {
        if ($name === 'owners') {
            return [
                'name' => 'owners',
                'columns' => [
                    ['name' => 'id', 'type' => 'bigint', 'notnull' => true, 'sequence' => true],
                    ['name' => 'label', 'type' => 'char', 'length' => 50, 'notnull' => true, 'default' => ''],
                ],
                'keys' => [],
                'indexes' => [],
            ];
        }

        return [
            'name' => 'widgets',
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'notnull' => true, 'sequence' => true],
                ['name' => 'title', 'type' => 'char', 'length' => 100, 'notnull' => true, 'default' => 'untitled'],
                ['name' => 'quantity', 'type' => 'int', 'length' => 10, 'notnull' => true, 'default' => 0],
            ],
            'keys' => [],
            'indexes' => [['name' => 'title_idx', 'fields' => ['title']]],
        ];
    }

    private function columnType(string $column): string
    {
        $row = $this->wpdb->get_row(
            $this->wpdb->prepare(
                sprintf('SHOW COLUMNS FROM `%s` LIKE %%s', $this->tables->physical('widgets')),
                $column,
            ),
            ARRAY_A,
        );

        return strtolower((string) ($row['Type'] ?? ''));
    }

    private function dropTables(): void
    {
        foreach (['widgets', 'owners'] as $name) {
            $this->wpdb->query(sprintf('DROP TABLE IF EXISTS `%s`', $this->tables->physical($name)));
        }
    }
}
