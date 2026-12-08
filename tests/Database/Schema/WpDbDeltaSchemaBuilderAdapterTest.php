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

use InvalidArgumentException;
use Middag\Framework\Database\Contract\SchemaBuilderAdapterInterface;
use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\WordPress\Database\Schema\WpDbDeltaSchemaBuilderAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Tests\Database\Schema\Fixtures\OwnersSchema;
use Middag\WordPress\Tests\Database\Schema\Fixtures\WidgetsSchema;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(WpDbDeltaSchemaBuilderAdapter::class)]
final class WpDbDeltaSchemaBuilderAdapterTest extends TestCase
{
    private FakeSchemaWpdb $wpdb;

    private SchemaBuilder $builder;

    private WpDbDeltaSchemaBuilderAdapter $adapter;

    protected function setUp(): void
    {
        $this->wpdb = new FakeSchemaWpdb();
        $this->builder = (new SchemaBuilder())->loadFromClasses([WidgetsSchema::class, OwnersSchema::class]);
        $this->adapter = new WpDbDeltaSchemaBuilderAdapter($this->wpdb, new WpTableNames($this->wpdb, 'acme_'), $this->builder);

        $GLOBALS['__wp_test_dbdelta'] = [];
        $GLOBALS['__wp_test_dbdelta_messages'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_dbdelta'], $GLOBALS['__wp_test_dbdelta_messages']);
    }

    #[Test]
    public function implementsTheFrameworkContract(): void
    {
        self::assertInstanceOf(SchemaBuilderAdapterInterface::class, $this->adapter);
    }

    #[Test]
    public function appliesAdditivelyAndRefusesAlteration(): void
    {
        $this->stubs();

        // createTable(): a dry run first, then the real run, with the full statement.
        $this->adapter->createTable($this->builder->table('widgets') ?? []);

        self::assertCount(2, $GLOBALS['__wp_test_dbdelta']);
        self::assertFalse($GLOBALS['__wp_test_dbdelta'][0]['execute']);
        self::assertTrue($GLOBALS['__wp_test_dbdelta'][1]['execute']);
        self::assertSame($GLOBALS['__wp_test_dbdelta'][0]['sql'], $GLOBALS['__wp_test_dbdelta'][1]['sql']);
        self::assertStringStartsWith('CREATE TABLE wp_acme_widgets (', $GLOBALS['__wp_test_dbdelta'][1]['sql']);
        self::assertStringContainsString('DEFAULT CHARACTER SET utf8mb4', $GLOBALS['__wp_test_dbdelta'][1]['sql']);

        // addColumn() and addIndex() render the whole table, the new element included.
        $GLOBALS['__wp_test_dbdelta'] = [];
        $this->adapter->addColumn('widgets', ['name' => 'weight', 'type' => 'int', 'notnull' => false]);
        self::assertCount(2, $GLOBALS['__wp_test_dbdelta']);
        self::assertStringContainsString("\n  `weight` INT(11),", $GLOBALS['__wp_test_dbdelta'][1]['sql']);
        self::assertStringContainsString('`title` VARCHAR(100)', $GLOBALS['__wp_test_dbdelta'][1]['sql']);

        $GLOBALS['__wp_test_dbdelta'] = [];
        $this->adapter->addIndex('widgets', ['name' => 'extra_idx', 'fields' => ['quantity']]);
        self::assertCount(2, $GLOBALS['__wp_test_dbdelta']);
        self::assertStringContainsString('KEY `extra_idx` (`quantity`)', $GLOBALS['__wp_test_dbdelta'][1]['sql']);

        // A type change is refused naming the column, and nothing runs.
        foreach (['Changed type of wp_acme_widgets.title from varchar(50) to varchar(100)', 'Changed default value of wp_acme_widgets.title from a to b'] as $message) {
            $GLOBALS['__wp_test_dbdelta'] = [];
            $GLOBALS['__wp_test_dbdelta_messages'] = ['wp_acme_widgets.title' => $message];

            try {
                $this->adapter->createTable($this->builder->table('widgets') ?? []);
                self::fail('The alteration must be refused.');
            } catch (MiddagPersistenceException $exception) {
                self::assertStringContainsString('wp_acme_widgets.title', $exception->getMessage());
            }

            self::assertCount(1, $GLOBALS['__wp_test_dbdelta'], 'Only the dry run may have happened.');
            self::assertFalse($GLOBALS['__wp_test_dbdelta'][0]['execute']);
        }
    }

    #[Test]
    public function integerDisplayWidthAndCaseAreNotATypeChange(): void
    {
        $this->stubs();

        foreach ([
            'Changed type of wp_acme_widgets.id from bigint(20) to BIGINT',
            'Changed type of wp_acme_widgets.id from bigint(20) unsigned to BIGINT UNSIGNED',
            'Changed type of wp_acme_widgets.quantity from int(11) unsigned to INT UNSIGNED',
            'Changed type of wp_acme_widgets.flag from tinyint(1) to TINYINT',
            'Changed type of wp_acme_widgets.n from smallint(6) to SMALLINT',
            'Changed type of wp_acme_widgets.n from mediumint(9) to MEDIUMINT',
        ] as $message) {
            $GLOBALS['__wp_test_dbdelta'] = [];
            $GLOBALS['__wp_test_dbdelta_messages'] = ['wp_acme_widgets.col' => $message];

            $this->adapter->createTable($this->builder->table('widgets') ?? []);

            self::assertCount(2, $GLOBALS['__wp_test_dbdelta'], $message);
        }
    }

    #[Test]
    public function aRealTypeChangeIsStillRefused(): void
    {
        $this->stubs();

        foreach ([
            'Changed type of wp_acme_widgets.title from varchar(100) to VARCHAR(255)',
            'Changed type of wp_acme_widgets.price from decimal(10,2) to DECIMAL(12,2)',
            'Changed type of wp_acme_widgets.id from int(11) unsigned to BIGINT UNSIGNED',
            'Changed type of wp_acme_widgets.id from int(11) to INT UNSIGNED',
        ] as $message) {
            $GLOBALS['__wp_test_dbdelta'] = [];
            $GLOBALS['__wp_test_dbdelta_messages'] = ['wp_acme_widgets.col' => $message];

            try {
                $this->adapter->createTable($this->builder->table('widgets') ?? []);
                self::fail('The alteration must be refused: ' . $message);
            } catch (MiddagPersistenceException) {
                self::assertCount(1, $GLOBALS['__wp_test_dbdelta']);
            }
        }
    }

    #[Test]
    public function aMessageThatIsNotAnAlterationDoesNotStopTheRun(): void
    {
        $this->stubs();
        $GLOBALS['__wp_test_dbdelta_messages'] = ['wp_acme_widgets' => 'Created table wp_acme_widgets', 'wp_acme_widgets.weight' => 'Added column wp_acme_widgets.weight'];

        $this->adapter->createTable($this->builder->table('widgets') ?? []);

        self::assertCount(2, $GLOBALS['__wp_test_dbdelta']);
    }

    #[Test]
    public function aFailureReportedByWpdbIsAnException(): void
    {
        $this->stubs();
        $wpdb = new class extends FakeSchemaWpdb {
            public function query(string $query): bool
            {
                $this->last_error = 'boom';

                return false;
            }
        };
        $adapter = new WpDbDeltaSchemaBuilderAdapter($wpdb, new WpTableNames($wpdb, 'acme_'), $this->builder);

        $this->expectException(MiddagPersistenceException::class);
        $this->expectExceptionMessage('boom');

        $adapter->dropTable('widgets');
    }

    #[Test]
    public function addColumnForAnUnknownTableIsRefused(): void
    {
        $this->stubs();

        $this->expectException(MiddagPersistenceException::class);

        $this->adapter->addColumn('nope', ['name' => 'a', 'type' => 'int']);
    }

    #[Test]
    #[RunInSeparateProcess]
    public function checksExistenceAndLoadsUpgradeFile(): void
    {
        // On a front request dbDelta() is not defined: the adapter requires upgrade.php.
        $dir = ABSPATH . 'wp-admin/includes';
        if (!is_dir($dir)) {
            mkdir($dir, 0o777, true);
        }

        file_put_contents(
            $dir . '/upgrade.php',
            "<?php\nrequire_once " . var_export(dirname(__DIR__, 2) . '/stubs/wp-schema-stubs.php', true) . ";\n",
        );

        $wpdb = new FakeSchemaWpdb();
        $wpdb->tables = ['wp_acme_widgets' => ['columns' => ['id', 'title'], 'indexes' => ['PRIMARY' => ['id'], 'title_idx' => ['title']]]];

        $adapter = new WpDbDeltaSchemaBuilderAdapter($wpdb, new WpTableNames($wpdb, 'acme_'), $this->builder);

        self::assertFalse(function_exists('dbDelta'));

        $adapter->createTable($this->builder->table('widgets') ?? []);

        self::assertTrue(function_exists('dbDelta'));
        self::assertCount(2, $GLOBALS['__wp_test_dbdelta']);

        // The checks answer by the physical name, whether the caller gives it logical or physical.
        self::assertTrue($adapter->tableExists('widgets'));
        self::assertFalse($adapter->tableExists('wp_acme_widgets'), 'a physical name is prefixed again: logical names only');
        self::assertFalse($adapter->tableExists('owners'));
        self::assertTrue($adapter->columnExists('widgets', 'title'));
        self::assertFalse($adapter->columnExists('widgets', 'weight'));
        self::assertFalse($adapter->columnExists('owners', 'id'));
        self::assertTrue($adapter->indexExistsOnColumns('widgets', ['title']));
        self::assertTrue($adapter->indexExistsOnColumns('widgets', ['id']));
        self::assertFalse($adapter->indexExistsOnColumns('widgets', ['title', 'id']));
        self::assertFalse($adapter->indexExistsOnColumns('owners', ['id']));

        // The checks are prepared queries with the name escaped for LIKE.
        $prepares = array_values(array_filter($wpdb->calls, static fn (array $call): bool => $call['method'] === 'prepare'));
        self::assertNotEmpty($prepares);
        self::assertSame('SHOW TABLES LIKE %s', $prepares[0]['args'][0]);
        self::assertSame('wp\_acme\_widgets', $prepares[0]['args'][1]);
    }

    #[Test]
    public function dropHelpersRefuseABadName(): void
    {
        $this->stubs();

        $this->expectException(InvalidArgumentException::class);

        $this->adapter->dropColumn('widgets', 'a; DROP');
    }

    private function stubs(): void
    {
        require_once dirname(__DIR__, 2) . '/stubs/wp-schema-stubs.php';
    }
}
