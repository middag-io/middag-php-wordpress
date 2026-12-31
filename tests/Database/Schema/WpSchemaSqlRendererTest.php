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
use Middag\Framework\Database\Contract\ConnectionInterface;
use Middag\Framework\Database\Schema\MysqlSchemaBuilderAdapter;
use Middag\Framework\Database\Schema\SchemaAttributeReader;
use Middag\WordPress\Database\Schema\WpSchemaSqlRenderer;
use Middag\WordPress\Tests\Database\Schema\Fixtures\WidgetsSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class WpSchemaSqlRendererTest extends TestCase
{
    private const string CHARSET = 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci';

    #[Test]
    public function rendersDbDeltaFormAndTypeMap(): void
    {
        $descriptor = (new SchemaAttributeReader())->read(WidgetsSchema::class);

        $sql = (new WpSchemaSqlRenderer())->render($descriptor, 'wp_acme_widgets', self::CHARSET);

        self::assertSame(
            "CREATE TABLE wp_acme_widgets (\n"
            . "  `id` BIGINT(20) NOT NULL AUTO_INCREMENT,\n"
            . "  `title` VARCHAR(100) NOT NULL DEFAULT 'untitled',\n"
            . "  `quantity` INT(10) NOT NULL DEFAULT '0',\n"
            . "  `notes` TEXT,\n"
            . "  PRIMARY KEY  (`id`),\n"
            . "  KEY `owner` (`owner_id`),\n"
            . "  KEY `title_idx` (`title`),\n"
            . "  UNIQUE KEY `quantity_uniq` (`quantity`,`title`)\n"
            . ') ' . self::CHARSET . ';',
            $sql,
        );

        // A foreign key is a plain KEY, never a constraint.
        self::assertStringNotContainsString('FOREIGN KEY', $sql);
        self::assertStringNotContainsString('REFERENCES', $sql);
        // PRIMARY KEY is followed by two spaces, as dbDelta() requires.
        self::assertStringContainsString('PRIMARY KEY  (`id`)', $sql);
    }

    /**
     * @param array<string, mixed> $column
     */
    #[Test]
    #[DataProvider('typeMap')]
    public function mapsTypesAsTheFrameworkMysqlAdapterDoes(array $column): void
    {
        $descriptor = ['name' => 't', 'columns' => [['name' => 'c', 'notnull' => false, 'sequence' => false] + $column]];

        $wpSql = (new WpSchemaSqlRenderer())->render($descriptor, 'wp_t', '');
        $frameworkSql = $this->frameworkSql($descriptor);

        preg_match('/^  `c` (\S+)/m', $wpSql, $wp);
        preg_match('/^  `?c`? (\S+)/m', $frameworkSql, $framework);

        self::assertNotEmpty($wp);
        // The one difference is the integer display width, which the renderer
        // writes as MariaDB reports it so dbDelta() reads no type change.
        $withoutWidth = static fn (string $type): string => (string) preg_replace('/^(INT|BIGINT|SMALLINT)\(\d+\)$/', '$1', $type);
        self::assertSame($withoutWidth($framework[1]), $withoutWidth($wp[1]));

        if (\in_array($column['type'], ['int', 'integer', 'bigint', 'smallint'], true)) {
            self::assertMatchesRegularExpression('/^(INT|BIGINT|SMALLINT)\(\d+\)$/', $wp[1], 'An integer column carries its display width.');
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function typeMap(): iterable
    {
        foreach ([
            ['int', 11], ['int', null], ['integer', null], ['bigint', null], ['smallint', null], ['char', 20], ['varchar', null],
            ['text', null], ['float', null], ['number', null], ['decimal', 8], ['numeric', null],
            ['datetime', null], ['date', null], ['boolean', null], ['bool', null], ['blob', null], ['binary', null], ['unknown', null],
        ] as [$type, $length]) {
            yield $type . ($length === null ? '' : '(' . $length . ')') => [['type' => $type, 'length' => $length] + ($type === 'decimal' ? ['decimals' => 3] : [])];
        }
    }

    /**
     * The framework's MySQL adapter writes `longtext` as `TEXT`, which stops at
     * 64 KB; the renderer keeps the size a column is declared with.
     */
    #[Test]
    public function textAndBlobColumnsKeepTheirDeclaredSize(): void
    {
        foreach (['text' => 'TEXT', 'mediumtext' => 'MEDIUMTEXT', 'longtext' => 'LONGTEXT', 'blob' => 'BLOB', 'mediumblob' => 'MEDIUMBLOB', 'longblob' => 'LONGBLOB'] as $type => $sql) {
            $descriptor = ['name' => 't', 'columns' => [['name' => 'c', 'type' => $type, 'notnull' => false, 'default' => 'ignored']]];
            $rendered = (new WpSchemaSqlRenderer())->render($descriptor, 'wp_t', '');

            self::assertMatchesRegularExpression('/^  `c` ' . $sql . '$/m', $rendered, $type);
            self::assertStringNotContainsString('DEFAULT', $rendered, $type . ' takes no default');
        }
    }

    #[Test]
    public function everyDefaultIsInSingleQuotes(): void
    {
        $descriptor = ['name' => 't', 'columns' => [
            ['name' => 'a', 'type' => 'int', 'default' => 5],
            ['name' => 'b', 'type' => 'char', 'length' => 10, 'default' => 'open'],
            ['name' => 'c', 'type' => 'text', 'default' => 'ignored'],
            ['name' => 'd', 'type' => 'boolean', 'default' => false],
            ['name' => 'e', 'type' => 'boolean', 'default' => true],
        ]];

        $sql = (new WpSchemaSqlRenderer())->render($descriptor, 'wp_t', '');

        self::assertStringContainsString("`a` INT(11) DEFAULT '5'", $sql);
        self::assertStringContainsString("`b` VARCHAR(10) DEFAULT 'open'", $sql);
        self::assertStringNotContainsString('ignored', $sql);
        self::assertStringContainsString("`d` TINYINT(1) DEFAULT '0'", $sql, 'a false boolean is 0, not an empty string');
        self::assertStringContainsString("`e` TINYINT(1) DEFAULT '1'", $sql);
    }

    #[Test]
    public function aDefaultWithAQuoteOrABackslashIsRefused(): void
    {
        foreach (["it's", 'C:\temp'] as $default) {
            $descriptor = ['name' => 't', 'columns' => [['name' => 'b', 'type' => 'char', 'length' => 10, 'default' => $default]]];

            try {
                (new WpSchemaSqlRenderer())->render($descriptor, 'wp_t', '');
                self::fail('Refused: ' . $default);
            } catch (InvalidArgumentException $invalidArgumentException) {
                self::assertStringContainsString('"b"', $invalidArgumentException->getMessage());
            }
        }
    }

    #[Test]
    public function aPrimaryKeyOfTheDescriptorIsUsedWhenThereIsNoSequenceColumn(): void
    {
        $descriptor = ['name' => 't', 'columns' => [
            ['name' => 'a', 'type' => 'int', 'notnull' => true],
            ['name' => 'b', 'type' => 'int', 'notnull' => true],
        ], 'keys' => [['type' => 'primary', 'fields' => ['a', 'b'], 'name' => 'primary']]];

        self::assertStringContainsString('PRIMARY KEY  (`a`,`b`)', (new WpSchemaSqlRenderer())->render($descriptor, 'wp_t', ''));
    }

    /**
     * @param array<string, mixed> $descriptor
     */
    #[Test]
    #[DataProvider('badDescriptors')]
    public function refusesANameThatIsNotABareIdentifier(array $descriptor, string $physical): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new WpSchemaSqlRenderer())->render($descriptor, $physical, '');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function badDescriptors(): iterable
    {
        yield 'table' => [['name' => 't', 'columns' => []], 'wp_t; DROP'];

        yield 'column' => [['name' => 't', 'columns' => [['name' => 'a b', 'type' => 'int']]], 'wp_t'];

        yield 'index field' => [['name' => 't', 'columns' => [], 'indexes' => [['name' => 'i', 'fields' => ['a`']]]], 'wp_t'];

        yield 'index name' => [['name' => 't', 'columns' => [], 'indexes' => [['name' => 'i x', 'fields' => ['a']]]], 'wp_t'];

        yield 'index without columns' => [['name' => 't', 'columns' => [], 'indexes' => [['name' => 'i', 'fields' => []]]], 'wp_t'];
    }

    #[Test]
    public function aKeyThatNamesItsFieldsInColumnsIsRefusedAndTheErrorSaysWhatToWrite(): void
    {
        $id = ['name' => 'id', 'type' => 'bigint', 'sequence' => true];

        foreach ([
            'a primary key' => ['pk', ['keys' => [['name' => 'pk', 'type' => 'primary', 'columns' => ['a']]]]],
            'an index' => ['i', ['indexes' => [['name' => 'i', 'columns' => ['a']]]]],
            'null' => ['i', ['indexes' => [['name' => 'i', 'fields' => ['a'], 'columns' => null]]]],
            'a primary key that the sequence answers for' => ['pk', ['columns' => [$id], 'keys' => [['name' => 'pk', 'type' => 'primary', 'columns' => ['id']]]]],
        ] as $case => [$name, $descriptor]) {
            try {
                (new WpSchemaSqlRenderer())->render($descriptor + ['name' => 't', 'columns' => [['name' => 'a', 'type' => 'int']]], 'wp_t', '');
                self::fail('Accepted: ' . $case . '.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame(sprintf('Key "%s" names its columns in "columns". Write them in "fields".', $name), $exception->getMessage(), $case);
            }
        }
    }

    /**
     * @param array<string, mixed> $descriptor
     */
    private function frameworkSql(array $descriptor): string
    {
        $captured = '';
        $connection = new class($captured) implements ConnectionInterface {
            public function __construct(public string &$sql) {}

            public function execute(string $sql, array $params = []): int
            {
                $this->sql = $sql;

                return 0;
            }

            public function fetch(string $sql, array $params = []): ?array
            {
                return null;
            }

            public function fetchAll(string $sql, array $params = []): array
            {
                return [];
            }

            public function transaction(callable $work): mixed
            {
                return $work($this);
            }

            public function cursor(string $sql, array $params = []): iterable
            {
                return [];
            }
        };

        (new MysqlSchemaBuilderAdapter($connection))->createTable($descriptor);

        return $captured;
    }
}
