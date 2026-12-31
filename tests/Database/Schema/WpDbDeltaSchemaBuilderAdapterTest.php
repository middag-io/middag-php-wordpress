<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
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
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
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
        unset($GLOBALS['__wp_test_dbdelta'], $GLOBALS['__wp_test_dbdelta_messages'], $GLOBALS['__wp_test_dbdelta_statements'], $GLOBALS['__wp_test_dbdelta_ran'], $GLOBALS['__wp_test_filters']['query'], $GLOBALS['wpdb']);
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
    public function aDefaultTheServerWritesInAnotherFormIsNotAChange(): void
    {
        $this->stubs();

        foreach ([
            'Changed default value of wp_acme_measures.amount from 0.00 to 0',
            'Changed default value of wp_acme_measures.amount from -0.50 to -0.5',
            'Changed default value of wp_acme_measures.amount from 0.00 to -0',
            'Changed default value of wp_acme_measures.ratio from 1.5 to 1.50',
            'Changed default value of wp_acme_measures.tally from 7 to 007',
            "Changed default value of wp_acme_measures.tally from '7' to 7",
            'Changed default value of wp_acme_measures.happened from 2020-01-01 00:00:00 to 2020-01-01',
            'Changed default value of wp_acme_measures.happened from 2020-01-01 10:00:00.000000 to 2020-01-01 10:00:00',
        ] as $message) {
            $GLOBALS['__wp_test_dbdelta'] = [];
            $GLOBALS['__wp_test_dbdelta_messages'] = ['m' => $message];

            $this->adapter->createTable($this->measures());

            self::assertCount(2, $GLOBALS['__wp_test_dbdelta'], $message);
        }
    }

    #[Test]
    public function aDifferentDefaultValueIsStillRefused(): void
    {
        $this->stubs();

        foreach ([
            'Changed default value of wp_acme_measures.amount from 0.00 to 1',
            'Changed default value of wp_acme_measures.amount from 0.50 to -0.5',
            'Changed default value of wp_acme_measures.ratio from 1.5 to 1.25',
            'Changed default value of wp_acme_measures.tally from 7 to 8',
            'Changed default value of wp_acme_measures.happened from 2020-01-01 00:00:00 to 2020-01-02',
            'Changed default value of wp_acme_measures.day from 2020-01-01 to 2020-01-02',
            'Changed default value of wp_acme_measures.label from 0 to 00',
            // A column with no default (NULL) against a declared empty one.
            'Changed default value of wp_acme_measures.label from  to ',
        ] as $message) {
            $GLOBALS['__wp_test_dbdelta'] = [];
            $GLOBALS['__wp_test_dbdelta_messages'] = ['m' => $message];

            try {
                $this->adapter->createTable($this->measures());
                self::fail('The default change must be refused: ' . $message);
            } catch (MiddagPersistenceException) {
                self::assertCount(1, $GLOBALS['__wp_test_dbdelta']);
            }
        }
    }

    #[Test]
    public function aWiderTextOrBlobIsAppliedNotRefused(): void
    {
        $this->stubs();

        foreach ([
            'Changed type of wp_acme_widgets.notes from text to LONGTEXT',
            'Changed type of wp_acme_widgets.notes from mediumtext to LONGTEXT',
            'Changed type of wp_acme_widgets.notes from tinytext to TEXT',
            'Changed type of wp_acme_widgets.data from blob to LONGBLOB',
        ] as $message) {
            $GLOBALS['__wp_test_dbdelta'] = [];
            $GLOBALS['__wp_test_dbdelta_messages'] = ['m' => $message];

            $this->adapter->widen('widgets');

            self::assertCount(3, $GLOBALS['__wp_test_dbdelta'], 'the probe, the check and the run: ' . $message);
            self::assertTrue($GLOBALS['__wp_test_dbdelta'][2]['execute']);
        }
    }

    #[Test]
    public function aNarrowerOrCrossFamilyTypeIsStillRefused(): void
    {
        $this->stubs();

        foreach ([
            'Changed type of wp_acme_widgets.notes from longtext to TEXT',
            'Changed type of wp_acme_widgets.notes from text to LONGBLOB',
            'Changed type of wp_acme_widgets.notes from varchar(255) to TEXT',
        ] as $message) {
            $GLOBALS['__wp_test_dbdelta'] = [];
            $GLOBALS['__wp_test_dbdelta_messages'] = ['m' => $message];

            try {
                $this->adapter->createTable($this->builder->table('widgets') ?? []);
                self::fail('Refused: ' . $message);
            } catch (MiddagPersistenceException) {
                self::assertCount(1, $GLOBALS['__wp_test_dbdelta']);
            }
        }
    }

    #[Test]
    public function nothingRunsWhenNoColumnWidens(): void
    {
        $this->stubs();
        $GLOBALS['__wp_test_dbdelta'] = [];
        $GLOBALS['__wp_test_dbdelta_messages'] = ['m' => 'Changed type of wp_acme_widgets.id from bigint(20) to BIGINT'];

        $this->adapter->widen('widgets');

        self::assertCount(1, $GLOBALS['__wp_test_dbdelta'], 'the probe only');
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
            public function query(string $query): bool|int
            {
                if ($this->answers($query, $answer)) {
                    return $answer;
                }

                $this->last_error = "Duplicate entry 'ada' for key 'email'";

                return false;
            }
        };
        $adapter = new WpDbDeltaSchemaBuilderAdapter($wpdb, new WpTableNames($wpdb, 'acme_'), $this->builder);

        $this->expectException(MiddagPersistenceException::class);
        $this->expectExceptionMessage("Schema statement failed: Duplicate entry for key 'email'");

        $adapter->dropTable('widgets');
    }

    /**
     * `dbDelta()` checks no statement, and each query clears the error of the
     * one before: an earlier failure in the batch is the one reported.
     */
    #[Test]
    public function anEarlierStatementThatFailsInTheBatchIsReported(): void
    {
        $this->stubs();
        $GLOBALS['wpdb'] = $this->wpdb;
        $GLOBALS['__wp_test_dbdelta_statements'] = [
            ['ALTER TABLE wp_acme_widgets ADD COLUMN `weight` INT(11)', "Duplicate column name 'weight'"],
            ['ALTER TABLE wp_acme_widgets ADD KEY `extra_idx` (`quantity`)', ''],
        ];

        try {
            $this->adapter->createTable($this->builder->table('widgets') ?? []);
            self::fail('The failed statement must be reported.');
        } catch (MiddagPersistenceException $middagPersistenceException) {
            self::assertSame('dbDelta() failed for wp_acme_widgets: The database refused it. (statement: ALTER TABLE wp_acme_widgets ADD COLUMN `weight` INT(11))', $middagPersistenceException->getMessage());
        }

        self::assertCount(2, $GLOBALS['__wp_test_dbdelta_ran'], 'dbDelta() ran the rest of its batch');
        self::assertSame([], $GLOBALS['__wp_test_filters']['query'] ?? [], 'the filter is removed after the run');
    }

    #[Test]
    public function theFirstOfSeveralFailuresAndTheLastStatementAreReported(): void
    {
        $this->stubs();
        $GLOBALS['wpdb'] = $this->wpdb;

        $GLOBALS['__wp_test_dbdelta_statements'] = [
            ['ALTER TABLE wp_acme_widgets ADD COLUMN `a` INT(11)', 'first'],
            ['ALTER TABLE wp_acme_widgets ADD COLUMN `b` INT(11)', 'second'],
        ];

        try {
            $this->adapter->createTable($this->builder->table('widgets') ?? []);
            self::fail('The first failure must be reported.');
        } catch (MiddagPersistenceException $middagPersistenceException) {
            self::assertStringContainsString(': The database refused it. (statement: ALTER TABLE wp_acme_widgets ADD COLUMN `a` INT(11))', $middagPersistenceException->getMessage());
        }

        $GLOBALS['__wp_test_dbdelta_statements'] = [
            ['ALTER TABLE wp_acme_widgets ADD COLUMN `a` INT(11)', ''],
            ['ALTER TABLE wp_acme_widgets ADD COLUMN `b` INT(11)', 'last'],
        ];

        $this->expectException(MiddagPersistenceException::class);
        $this->expectExceptionMessage(': The database refused it. (statement: ALTER TABLE wp_acme_widgets ADD COLUMN `b` INT(11))');

        $this->adapter->createTable($this->builder->table('widgets') ?? []);
    }

    /**
     * `dbDelta()` describes a table before it creates it; the error of that
     * read is not a failure of the run.
     */
    #[Test]
    public function aFailedReadOfDbDeltaIsNotAFailure(): void
    {
        $this->stubs();
        $GLOBALS['wpdb'] = $this->wpdb;
        $GLOBALS['__wp_test_dbdelta_statements'] = [
            ['DESCRIBE wp_acme_widgets;', "Table 'wordpress.wp_acme_widgets' doesn't exist"],
            ['CREATE TABLE wp_acme_widgets (`id` BIGINT(20))', ''],
        ];

        $this->adapter->createTable($this->builder->table('widgets') ?? []);

        $GLOBALS['__wp_test_dbdelta_statements'] = [['SHOW INDEX FROM wp_acme_widgets;', 'gone']];

        $this->adapter->createTable($this->builder->table('widgets') ?? []);

        self::assertCount(3, $GLOBALS['__wp_test_dbdelta_ran']);
    }

    /**
     * A default the server writes another way (`1.5` for `1.50`) is the
     * declared one: its `SET DEFAULT` is not sent, while a statement on
     * another column or table still runs.
     */
    #[Test]
    public function theSetDefaultOfAnUnchangedDefaultIsNotSent(): void
    {
        $this->stubs();
        $GLOBALS['wpdb'] = $this->wpdb;
        $GLOBALS['__wp_test_dbdelta_messages'] = [
            'wp_acme_measures.ratio' => 'Changed default value of wp_acme_measures.ratio from 1.5 to 1.50',
            'wp_acme_measures.amount' => 'Changed default value of wp_acme_measures.amount from 0.00 to 0',
        ];
        $GLOBALS['__wp_test_dbdelta_statements'] = [
            ["ALTER TABLE wp_acme_measures ALTER COLUMN `ratio` SET DEFAULT '1.50'", ''],
            ["ALTER TABLE wp_acme_measures ALTER COLUMN `amount` SET DEFAULT '0'", ''],
            ["ALTER TABLE wp_acme_measures ALTER COLUMN `tally` SET DEFAULT '007'", ''],
            ["ALTER TABLE wp_acme_other ALTER COLUMN `ratio` SET DEFAULT '1.50'", ''],
            ['ALTER TABLE wp_acme_measures ADD COLUMN `extra` INT(11)', ''],
        ];

        $this->adapter->createTable($this->measures());

        self::assertSame([
            "ALTER TABLE wp_acme_measures ALTER COLUMN `tally` SET DEFAULT '007'",
            "ALTER TABLE wp_acme_other ALTER COLUMN `ratio` SET DEFAULT '1.50'",
            'ALTER TABLE wp_acme_measures ADD COLUMN `extra` INT(11)',
        ], $GLOBALS['__wp_test_dbdelta_ran']);
    }

    /**
     * A number with an exponent is the same default as the same number
     * written out: PHP writes a large float so (`1.0E+25`), and a `DOUBLE`
     * may be declared `1e3`.
     */
    #[Test]
    public function aDefaultWrittenWithAnExponentIsComparedByValue(): void
    {
        $this->stubs();
        $measures = $this->measures();
        $measures['columns'][2]['default'] = '1e3';

        foreach ([
            'Changed default value of wp_acme_measures.ratio from 1000 to 1e3',
            'Changed default value of wp_acme_measures.ratio from 1000.0 to 1E+3',
            'Changed default value of wp_acme_measures.ratio from 1e25 to 1.0E+25',
            'Changed default value of wp_acme_measures.ratio from 0.00125 to 1.25e-3',
            'Changed default value of wp_acme_measures.ratio from -1500 to -1.5e3',
        ] as $message) {
            $GLOBALS['__wp_test_dbdelta'] = [];
            $GLOBALS['__wp_test_dbdelta_messages'] = ['m' => $message];

            $this->adapter->createTable($measures);

            self::assertCount(2, $GLOBALS['__wp_test_dbdelta'], $message);
        }

        foreach ([
            'Changed default value of wp_acme_measures.ratio from 1000 to 1e4',
            'Changed default value of wp_acme_measures.ratio from 0.0125 to 1.25e-3',
            'Changed default value of wp_acme_measures.ratio from 1000 to 1e',
        ] as $message) {
            $GLOBALS['__wp_test_dbdelta'] = [];
            $GLOBALS['__wp_test_dbdelta_messages'] = ['m' => $message];

            try {
                $this->adapter->createTable($measures);
                self::fail('The default change must be refused: ' . $message);
            } catch (MiddagPersistenceException) {
                self::assertCount(1, $GLOBALS['__wp_test_dbdelta']);
            }
        }
    }

    /**
     * The message is `from <live> to <declared>`, and a text value may hold
     * " to ": the message is split where it ends with the declared value,
     * not at its last " to ".
     */
    #[Test]
    public function aValueThatHoldsToIsSplitAtTheDeclaredValue(): void
    {
        $this->stubs();
        $measures = $this->measures();
        $measures['columns'][7]['default'] = 'up to 5';

        // The live default, quoted, is the declared one.
        $GLOBALS['__wp_test_dbdelta_messages'] = ['m' => "Changed default value of wp_acme_measures.label from 'up to 5' to up to 5"];
        $this->adapter->createTable($measures);
        self::assertCount(2, $GLOBALS['__wp_test_dbdelta']);

        // Another live default is a change, and the message names both whole.
        $GLOBALS['__wp_test_dbdelta'] = [];
        $GLOBALS['__wp_test_dbdelta_messages'] = ['m' => 'Changed default value of wp_acme_measures.label from up to 4 to up to 5'];

        $this->expectException(MiddagPersistenceException::class);
        $this->expectExceptionMessage('from up to 4 to up to 5');

        $this->adapter->createTable($measures);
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
                ['name' => 'tally', 'type' => 'int', 'length' => 10, 'notnull' => true, 'default' => '007'],
                ['name' => 'happened', 'type' => 'datetime', 'notnull' => true, 'default' => '2020-01-01'],
                ['name' => 'stamp', 'type' => 'datetime', 'notnull' => false],
                ['name' => 'day', 'type' => 'date', 'notnull' => true, 'default' => '2020-01-01'],
                ['name' => 'label', 'type' => 'char', 'length' => 10, 'notnull' => true, 'default' => '00'],
            ],
            'keys' => [],
            'indexes' => [],
        ];
    }
}
