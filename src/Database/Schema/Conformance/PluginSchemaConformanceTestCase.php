<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Database\Schema\Conformance;

use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\WordPress\Database\Schema\WpDbDeltaSchemaBuilderAdapter;
use Middag\WordPress\Database\Schema\WpMigrationRunner;
use Middag\WordPress\Database\Schema\WpSchemaSqlRenderer;
use Middag\WordPress\Database\Schema\WpSchemaUpgrader;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Persistence\VersionTracker;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * The schema of a WordPress product against its domain, on a real database
 * (WP-012, rule 46). A test case owned by this package, not a piece of the
 * framework kit: the package runs it on a fixture domain and a product
 * extends it with its own schema classes, in its integration suite on a
 * loaded WordPress.
 *
 * Its clauses: every table the domain names has a schema class that declares
 * every column the domain reads or writes; installing on an empty database
 * creates every table under `$wpdb->prefix . productPrefix() . name` with
 * its declared columns and keys; a second `dbDelta($sql, false)` reports no
 * change, so the SQL is in the form `dbDelta()` parses; a column added to a
 * descriptor is added by the upgrade; a changed type is refused with the
 * column named and nothing run; two product prefixes on one database never
 * touch each other's tables.
 *
 * Every clause drops the tables of its prefixes before and after it runs.
 *
 * @api
 */
abstract class PluginSchemaConformanceTestCase extends TestCase
{
    #[Test]
    final public function everyDomainTableHasASchemaClassWithEveryColumn(): void
    {
        $builder = $this->schema();

        foreach ($this->domainColumns() as $table => $columns) {
            $this->assertNotNull($builder->table($table), sprintf('The domain uses the table "%s", which no schema class declares.', $table));
            $declared = array_column($builder->columns($table), 'name');

            foreach ($columns as $column) {
                $this->assertContains($column, $declared, sprintf('The domain uses the column "%s.%s", which its schema class does not declare.', $table, $column));
            }
        }
    }

    #[Test]
    final public function installingCreatesEveryTableWithItsColumnsAndKeys(): void
    {
        $this->onCleanTables([$this->productPrefix()], function (): void {
            $this->runner($this->productPrefix(), $this->schema())->install();
            $wpdb = $this->wpdb();

            foreach ($this->schema()->all() as $descriptor) {
                $name = (string) $descriptor['name'];
                $physical = $wpdb->prefix . $this->productPrefix() . $name;
                $this->assertSame($physical, $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($physical))), sprintf('The table "%s" was not created as "%s".', $name, $physical));

                $columns = array_map('strval', $wpdb->get_col(sprintf('SHOW COLUMNS FROM `%s`', $physical)));

                foreach ($descriptor['columns'] ?? [] as $column) {
                    $this->assertContains($column['name'], $columns, sprintf('The column "%s.%s" was not created.', $name, $column['name']));
                }

                $indexes = array_map('strval', $wpdb->get_col(sprintf('SHOW INDEX FROM `%s`', $physical), 2));

                foreach ($descriptor['indexes'] ?? [] as $index) {
                    $this->assertContains($index['name'], $indexes, sprintf('The index "%s" of "%s" was not created.', $index['name'], $name));
                }

                if ($this->hasPrimaryKey($descriptor)) {
                    $this->assertContains('PRIMARY', $indexes, sprintf('The table "%s" has no primary key.', $name));
                }
            }
        });
    }

    #[Test]
    final public function aSecondDbDeltaReportsNoChange(): void
    {
        $this->onCleanTables([$this->productPrefix()], function (): void {
            $this->runner($this->productPrefix(), $this->schema())->install();
            $wpdb = $this->wpdb();
            $renderer = new WpSchemaSqlRenderer();

            require_once \constant('ABSPATH') . 'wp-admin/includes/upgrade.php';

            foreach ($this->schema()->all() as $descriptor) {
                $sql = $renderer->render($descriptor, $wpdb->prefix . $this->productPrefix() . $descriptor['name'], $wpdb->get_charset_collate());
                $this->assertSame([], dbDelta($sql, false), sprintf('dbDelta() reads the installed table "%s" as different from its SQL.', $descriptor['name']));
            }
        });
    }

    #[Test]
    final public function aColumnAddedToADescriptorIsAddedByTheUpgrade(): void
    {
        $this->onCleanTables([$this->productPrefix()], function (): void {
            $option = $this->versionOption($this->productPrefix());
            $this->runner($this->productPrefix(), $this->schema())->install();
            update_option($option, 1, true);

            $extended = new SchemaBuilder();
            $first = null;

            foreach ($this->schema()->all() as $descriptor) {
                if ($first === null) {
                    $first = (string) $descriptor['name'];
                    $descriptor['columns'][] = ['name' => 'kit_added_column', 'type' => 'int', 'notnull' => false];
                }

                $extended->register($descriptor);
            }

            $this->assertNotNull($first, 'The schema classes declare no table.');

            (new WpSchemaUpgrader($this->runner($this->productPrefix(), $extended), 2))->run();

            $adapter = $this->adapter($this->productPrefix(), $extended);
            $this->assertTrue($adapter->columnExists($first, 'kit_added_column'), 'The upgrade did not add the new column.');
            $this->assertSame(2, (int) get_option($option));
        });
    }

    #[Test]
    final public function aChangedTypeIsRefusedNamingTheColumn(): void
    {
        $this->onCleanTables([$this->productPrefix()], function (): void {
            $this->runner($this->productPrefix(), $this->schema())->install();
            $wpdb = $this->wpdb();

            foreach ($this->schema()->all() as $descriptor) {
                foreach ($descriptor['columns'] ?? [] as $position => $column) {
                    if (($column['sequence'] ?? false) === true) {
                        continue;
                    }

                    $physical = $wpdb->prefix . $this->productPrefix() . $descriptor['name'];
                    $before = $this->columnType($physical, (string) $column['name']);
                    $changed = $descriptor;
                    $changed['columns'][$position] = ['name' => $column['name'], 'type' => $before === 'longtext' ? 'int' : 'text', 'notnull' => false];
                    $builder = (new SchemaBuilder())->register($changed);

                    try {
                        $this->adapter($this->productPrefix(), $builder)->createTable($changed);
                        $this->fail(sprintf('The type change of "%s.%s" was not refused.', $descriptor['name'], $column['name']));
                    } catch (MiddagPersistenceException $exception) {
                        $this->assertStringContainsString((string) $column['name'], $exception->getMessage());
                    }

                    $this->assertSame($before, $this->columnType($physical, (string) $column['name']), 'A refused change altered the column.');

                    return;
                }
            }

            $this->fail('The schema classes declare no column whose type a test can change.');
        });
    }

    #[Test]
    final public function twoPrefixesOnOneDatabaseDoNotTouchEachOther(): void
    {
        $other = $this->productPrefix() . 'kit_';

        $this->onCleanTables([$this->productPrefix(), $other], function () use ($other): void {
            $this->runner($this->productPrefix(), $this->schema())->install();
            $this->runner($other, $this->schema())->install();

            foreach ($this->schema()->all() as $descriptor) {
                $this->adapter($other, $this->schema())->dropTable((string) $descriptor['name']);
            }

            foreach ($this->schema()->all() as $descriptor) {
                $this->assertTrue($this->adapter($this->productPrefix(), $this->schema())->tableExists((string) $descriptor['name']), sprintf('Dropping the tables of another prefix removed "%s".', $descriptor['name']));
                $this->assertFalse($this->adapter($other, $this->schema())->tableExists((string) $descriptor['name']));
            }
        });
    }

    /**
     * The classes that carry the product's schema attributes.
     *
     * @return list<class-string>
     */
    abstract protected function schemaClasses(): array;

    /**
     * Logical table name to the columns the domain's repositories read or write.
     *
     * @return array<string, list<string>>
     */
    abstract protected function domainColumns(): array;

    /**
     * The product's table prefix after the site prefix (`WpProductOptions::$tablePrefix`).
     */
    abstract protected function productPrefix(): string;

    private function schema(): SchemaBuilder
    {
        return (new SchemaBuilder())->loadFromClasses($this->schemaClasses());
    }

    private function wpdb(): wpdb
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;
        $this->assertInstanceOf(wpdb::class, $wpdb, 'The schema kit runs on a loaded WordPress.');

        return $wpdb;
    }

    private function adapter(string $prefix, SchemaBuilder $builder): WpDbDeltaSchemaBuilderAdapter
    {
        return new WpDbDeltaSchemaBuilderAdapter($this->wpdb(), new WpTableNames($this->wpdb(), $prefix), $builder);
    }

    private function runner(string $prefix, SchemaBuilder $builder): WpMigrationRunner
    {
        return WpMigrationRunner::make($builder, $this->adapter($prefix, $builder), new VersionTracker($this->versionOption($prefix)));
    }

    private function versionOption(string $prefix): string
    {
        return $prefix . 'schema_version';
    }

    /**
     * @param array<string, mixed> $descriptor
     */
    private function hasPrimaryKey(array $descriptor): bool
    {
        foreach ($descriptor['columns'] ?? [] as $column) {
            if (($column['sequence'] ?? false) === true) {
                return true;
            }
        }

        foreach ($descriptor['keys'] ?? [] as $key) {
            if (($key['type'] ?? null) === 'primary') {
                return true;
            }
        }

        return false;
    }

    private function columnType(string $physical, string $column): string
    {
        $row = $this->wpdb()->get_row($this->wpdb()->prepare(sprintf('SHOW COLUMNS FROM `%s` LIKE %%s', $physical), $column), ARRAY_A);

        return strtolower((string) ($row['Type'] ?? ''));
    }

    /**
     * Run a clause between two drops of every table of the prefixes, and of
     * their version and lock options.
     *
     * @param list<string> $prefixes
     */
    private function onCleanTables(array $prefixes, callable $clause): void
    {
        $this->dropAll($prefixes);

        try {
            $clause();
        } finally {
            $this->dropAll($prefixes);
        }
    }

    /**
     * @param list<string> $prefixes
     */
    private function dropAll(array $prefixes): void
    {
        foreach ($prefixes as $prefix) {
            foreach ($this->schema()->all() as $descriptor) {
                $this->adapter($prefix, $this->schema())->dropTable((string) $descriptor['name']);
            }

            delete_option($this->versionOption($prefix));
            delete_option($this->versionOption($prefix) . '_lock');
        }
    }
}
