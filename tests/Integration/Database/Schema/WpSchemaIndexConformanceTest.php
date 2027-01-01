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

use Middag\Framework\Database\Conformance\SchemaIndexConformanceTestCase;
use Middag\Framework\Database\Contract\SchemaBuilderAdapterInterface;
use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\WordPress\Database\Schema\WpDbDeltaSchemaBuilderAdapter;
use Middag\WordPress\Database\WpTableNames;
use wpdb;

/**
 * The indexes of a table made by `dbDelta()`, over a real WordPress.
 *
 * @internal
 */
final class WpSchemaIndexConformanceTest extends SchemaIndexConformanceTestCase
{
    protected function createAdapter(): SchemaBuilderAdapterInterface
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertInstanceOf(wpdb::class, $wpdb);

        $builder = new SchemaBuilder();
        $adapter = new WpDbDeltaSchemaBuilderAdapter($wpdb, new WpTableNames($wpdb, 'kit_'), $builder);

        // `dbDelta()` adds an index from the descriptor of the table, which a
        // plugin registers. The table of the kit has a name of the moment.
        return new class($adapter, $builder) implements SchemaBuilderAdapterInterface {
            public function __construct(private readonly SchemaBuilderAdapterInterface $adapter, private readonly SchemaBuilder $builder) {}

            public function createTable(array $descriptor): void
            {
                $this->builder->register($descriptor);
                $this->adapter->createTable($descriptor);
            }

            public function dropTable(string $tableName): void
            {
                $this->adapter->dropTable($tableName);
            }

            public function addColumn(string $tableName, array $column): void
            {
                $this->adapter->addColumn($tableName, $column);
            }

            public function dropColumn(string $tableName, string $columnName): void
            {
                $this->adapter->dropColumn($tableName, $columnName);
            }

            public function addIndex(string $tableName, array $index): void
            {
                $this->adapter->addIndex($tableName, $index);
            }

            public function dropIndex(string $tableName, string $indexName, array $fields): void
            {
                $this->adapter->dropIndex($tableName, $indexName, $fields);
            }

            public function tableExists(string $tableName): bool
            {
                return $this->adapter->tableExists($tableName);
            }

            public function columnExists(string $tableName, string $columnName): bool
            {
                return $this->adapter->columnExists($tableName, $columnName);
            }

            public function indexExistsOnColumns(string $tableName, array $columns): bool
            {
                return $this->adapter->indexExistsOnColumns($tableName, $columns);
            }
        };
    }
}
