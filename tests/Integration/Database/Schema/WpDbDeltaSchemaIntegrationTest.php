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

    #[Test]
    public function thePluginsStepAppliesATypeChangeAndTheUpgradeFinishes(): void
    {
        $builder = $this->builder();
        WpMigrationRunner::make($builder, new WpDbDeltaSchemaBuilderAdapter($this->wpdb, $this->tables, $builder), new VersionTracker('middaglib_it_schema_version'))->install();
        update_option('middaglib_it_schema_version', 1);

        $widened = $this->descriptor('widgets');
        $widened['columns'][1]['length'] = 150;
        $changing = (new SchemaBuilder())->register($widened)->register($this->descriptor('owners'));
        $connection = new WpdbConnectionAdapter($this->wpdb, $this->tables);
        $steps = [];

        $upgrader = new WpSchemaUpgrader(
            WpMigrationRunner::make($changing, new WpDbDeltaSchemaBuilderAdapter($this->wpdb, $this->tables, $changing), new VersionTracker('middaglib_it_schema_version')),
            2,
            beforeUpgrade: function (int $from, int $to) use ($connection, &$steps): void {
                $steps[] = [$from, $to];
                // What a plugin's beforeSchemaUpgrade() writes for version 2.
                if ($from < 2) {
                    $connection->execute(sprintf("ALTER TABLE `%s` MODIFY `title` VARCHAR(150) NOT NULL DEFAULT 'untitled'", $this->tables->physical('widgets')));
                }
            },
        );
        $upgrader->run();

        self::assertSame([[1, 2]], $steps);
        self::assertSame(2, (int) get_option('middaglib_it_schema_version'));
        self::assertSame('varchar(150)', $this->columnType('title'));
    }

    #[Test]
    public function anUpgradeWithoutAChangeOverNumericAndDateDefaultsDoesNotThrow(): void
    {
        $measures = [
            'name' => 'measures',
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'notnull' => true, 'sequence' => true],
                ['name' => 'amount', 'type' => 'decimal', 'length' => 10, 'decimals' => 2, 'notnull' => true, 'default' => '0'],
                ['name' => 'ratio', 'type' => 'float', 'notnull' => true, 'default' => '1.50'],
                ['name' => 'happened', 'type' => 'datetime', 'notnull' => true, 'default' => '2020-01-01'],
                ['name' => 'day', 'type' => 'date', 'notnull' => true, 'default' => '2020-01-01'],
                ['name' => 'tally', 'type' => 'int', 'length' => 10, 'notnull' => true, 'default' => '007'],
                ['name' => 'negative', 'type' => 'decimal', 'length' => 10, 'decimals' => 3, 'notnull' => true, 'default' => '-0.50'],
            ],
            'keys' => [],
            'indexes' => [],
        ];
        $builder = (new SchemaBuilder())->register($measures);
        $runner = WpMigrationRunner::make($builder, new WpDbDeltaSchemaBuilderAdapter($this->wpdb, $this->tables, $builder), new VersionTracker('middaglib_it_schema_version'));
        $runner->install();
        update_option('middaglib_it_schema_version', 1);

        $upgrader = new WpSchemaUpgrader($runner, 2);
        $upgrader->run();

        self::assertSame(2, (int) get_option('middaglib_it_schema_version'));
    }

    #[Test]
    public function anOldTextColumnIsWidenedToLongtextWithoutLosingData(): void
    {
        // The table as the renderer wrote it before: longtext and longblob as TEXT and BLOB.
        $physical = $this->tables->physical('documents');
        $this->wpdb->query(sprintf('CREATE TABLE `%s` (`id` BIGINT(20) NOT NULL AUTO_INCREMENT, `body` TEXT, `payload` BLOB, PRIMARY KEY (`id`)) %s', $physical, $this->wpdb->get_charset_collate()));
        $this->wpdb->insert($physical, ['body' => 'kept text', 'payload' => 'kept bytes']);

        $id = $this->wpdb->insert_id;
        update_option('middaglib_it_schema_version', 1);

        $documents = [
            'name' => 'documents',
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'notnull' => true, 'sequence' => true],
                ['name' => 'body', 'type' => 'longtext', 'notnull' => false],
                ['name' => 'payload', 'type' => 'longblob', 'notnull' => false],
            ],
            'keys' => [['name' => 'primary', 'type' => 'primary', 'fields' => ['id']]],
            'indexes' => [],
        ];
        $builder = (new SchemaBuilder())->register($documents);
        $upgrader = new WpSchemaUpgrader(WpMigrationRunner::make($builder, new WpDbDeltaSchemaBuilderAdapter($this->wpdb, $this->tables, $builder), new VersionTracker('middaglib_it_schema_version')), 2);

        $upgrader->run();

        self::assertSame(2, (int) get_option('middaglib_it_schema_version'));
        self::assertSame('longtext', $this->typeOf($physical, 'body'));
        self::assertSame('longblob', $this->typeOf($physical, 'payload'));
        self::assertSame(['body' => 'kept text', 'payload' => 'kept bytes'], $this->wpdb->get_row($this->wpdb->prepare(sprintf('SELECT body, payload FROM `%s` WHERE id = %%d', $physical), $id), ARRAY_A));

        // Past the 64 KB of TEXT.
        $long = str_repeat('x', 70000);
        // A plain statement: wpdb->update() checks lengths against the column metadata it cached before the widening.
        $this->wpdb->query($this->wpdb->prepare(sprintf('UPDATE `%s` SET body = %%s WHERE id = %%d', $physical), $long, $id));
        self::assertSame(70000, (int) $this->wpdb->get_var($this->wpdb->prepare(sprintf('SELECT LENGTH(body) FROM `%s` WHERE id = %%d', $physical), $id)));
    }

    #[Test]
    public function aLongtextColumnDeclaredAsTextIsNotShrunk(): void
    {
        $physical = $this->tables->physical('documents');
        $this->wpdb->query(sprintf('CREATE TABLE `%s` (`id` BIGINT(20) NOT NULL AUTO_INCREMENT, `body` LONGTEXT, PRIMARY KEY (`id`)) %s', $physical, $this->wpdb->get_charset_collate()));
        update_option('middaglib_it_schema_version', 1);

        $documents = [
            'name' => 'documents',
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'notnull' => true, 'sequence' => true],
                ['name' => 'body', 'type' => 'text', 'notnull' => false],
            ],
            'keys' => [['name' => 'primary', 'type' => 'primary', 'fields' => ['id']]],
            'indexes' => [],
        ];
        $builder = (new SchemaBuilder())->register($documents);
        $upgrader = new WpSchemaUpgrader(WpMigrationRunner::make($builder, new WpDbDeltaSchemaBuilderAdapter($this->wpdb, $this->tables, $builder), new VersionTracker('middaglib_it_schema_version')), 2);

        try {
            $upgrader->run();
            self::fail('Shrinking LONGTEXT to TEXT must be refused.');
        } catch (MiddagPersistenceException $middagPersistenceException) {
            self::assertStringContainsString('body', $middagPersistenceException->getMessage());
        }

        self::assertSame('longtext', $this->typeOf($physical, 'body'));
        self::assertSame(1, (int) get_option('middaglib_it_schema_version'));
    }

    /**
     * `dbDelta()` checks none of its statements, and each query clears the
     * error of the one before: a column that fails early in the batch fails
     * the run, while the statements after it still ran.
     */
    #[Test]
    public function aStatementThatFailsEarlyInTheBatchFailsTheRun(): void
    {
        $adapter = new WpDbDeltaSchemaBuilderAdapter($this->wpdb, $this->tables, $this->builder());
        $adapter->createTable($this->descriptor('widgets'));

        $extended = $this->descriptor('widgets');
        $extended['columns'][] = ['name' => 'weight', 'type' => 'int', 'notnull' => false];
        $extended['columns'][] = ['name' => 'height', 'type' => 'int', 'notnull' => false];

        // The ADD COLUMN of `weight` comes before the one of `height` in the
        // batch; the server refuses it.
        $break = static fn (string $query): string => str_contains($query, 'ADD COLUMN `weight`') ? str_replace('INT(11)', 'NO_SUCH_TYPE', $query) : $query;
        add_filter('query', $break);
        $shown = $this->wpdb->suppress_errors();

        try {
            $adapter->createTable($extended);
            self::fail('The failed statement must fail the run.');
        } catch (MiddagPersistenceException $middagPersistenceException) {
            self::assertStringContainsString('dbDelta() failed for ' . $this->tables->physical('widgets'), $middagPersistenceException->getMessage());
            self::assertStringContainsString('(statement: ALTER TABLE ' . $this->tables->physical('widgets') . ' ADD COLUMN `weight` NO_SUCH_TYPE)', $middagPersistenceException->getMessage());
        } finally {
            remove_filter('query', $break);
            $this->wpdb->suppress_errors($shown);
        }

        self::assertFalse($adapter->columnExists('widgets', 'weight'));
        self::assertTrue($adapter->columnExists('widgets', 'height'), 'the statement after it ran');
    }

    /**
     * A default the server writes another way (`1.5` for `1.50`, `0.00` for
     * `0`) is not set again: a second run of the same statement sends no
     * `ALTER TABLE`.
     */
    #[Test]
    public function aSecondRunSendsNoAlterForDefaultsTheServerWritesAnotherWay(): void
    {
        $measures = $this->measures();
        $builder = (new SchemaBuilder())->register($measures);
        $adapter = new WpDbDeltaSchemaBuilderAdapter($this->wpdb, $this->tables, $builder);
        $adapter->createTable($measures);

        $before = $this->alterTableCount();
        $adapter->createTable($measures);

        self::assertSame(0, $this->alterTableCount() - $before);
        self::assertSame('1.5', $this->defaultOf($this->tables->physical('measures'), 'ratio'), 'the default is the declared one');
    }

    /**
     * A `DOUBLE` default declared with an exponent (`1e3`, or PHP's
     * `1.0E+25` for a large float) is the same value the server reports
     * written out: the next run neither refuses nor alters it.
     */
    #[Test]
    public function aDoubleDefaultWithAnExponentIsNotAChange(): void
    {
        $measures = $this->measures();
        $measures['columns'][] = ['name' => 'scaled', 'type' => 'float', 'notnull' => true, 'default' => '1e3'];
        $measures['columns'][] = ['name' => 'huge', 'type' => 'float', 'notnull' => true, 'default' => 1.0E+25];
        $builder = (new SchemaBuilder())->register($measures);
        $adapter = new WpDbDeltaSchemaBuilderAdapter($this->wpdb, $this->tables, $builder);
        $adapter->createTable($measures);

        $before = $this->alterTableCount();
        $adapter->createTable($measures);
        $adapter->assertUnaltered('measures');

        self::assertSame(0, $this->alterTableCount() - $before);
        self::assertEqualsWithDelta(1000.0, (float) $this->defaultOf($this->tables->physical('measures'), 'scaled'), 0.0);
        self::assertEqualsWithDelta(1.0E+25, (float) $this->defaultOf($this->tables->physical('measures'), 'huge'), 0.0);
    }

    /**
     * @return array<string, mixed>
     */
    private function measures(): array
    {
        return [
            'name' => 'measures',
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'notnull' => true, 'sequence' => true],
                ['name' => 'amount', 'type' => 'decimal', 'length' => 10, 'decimals' => 2, 'notnull' => true, 'default' => '0'],
                ['name' => 'ratio', 'type' => 'float', 'notnull' => true, 'default' => '1.50'],
                ['name' => 'happened', 'type' => 'datetime', 'notnull' => true, 'default' => '2020-01-01'],
                ['name' => 'tally', 'type' => 'int', 'length' => 10, 'notnull' => true, 'default' => '007'],
            ],
            'keys' => [],
            'indexes' => [],
        ];
    }

    /** The `ALTER TABLE` statements this connection has run. */
    private function alterTableCount(): int
    {
        $row = $this->wpdb->get_row("SHOW SESSION STATUS LIKE 'Com_alter_table'", ARRAY_A);

        return (int) ($row['Value'] ?? -1);
    }

    private function defaultOf(string $physical, string $column): ?string
    {
        $row = $this->wpdb->get_row($this->wpdb->prepare(sprintf('SHOW COLUMNS FROM `%s` LIKE %%s', $physical), $column), ARRAY_A);

        return \is_array($row) && \is_string($row['Default'] ?? null) ? $row['Default'] : null;
    }

    private function typeOf(string $physical, string $column): string
    {
        $row = $this->wpdb->get_row($this->wpdb->prepare(sprintf('SHOW COLUMNS FROM `%s` LIKE %%s', $physical), $column), ARRAY_A);

        return strtolower((string) ($row['Type'] ?? ''));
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
        foreach (['widgets', 'owners', 'measures', 'documents'] as $name) {
            $this->wpdb->query(sprintf('DROP TABLE IF EXISTS `%s`', $this->tables->physical($name)));
        }
    }
}
