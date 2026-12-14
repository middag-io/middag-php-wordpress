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

use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\WordPress\Database\Schema\WpDbDeltaSchemaBuilderAdapter;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpdbSqlDialect;
use Middag\WordPress\Database\WpTableNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * A table name that already carries the site and plugin prefixes, on a real
 * WordPress: the connection's record helpers, the dialect and the schema
 * adapter still prefix it again, and WordPress hears about it through
 * `_doing_it_wrong()` once per name.
 *
 * @internal
 */
#[CoversClass(WpTableNames::class)]
#[CoversClass(WpdbConnectionAdapter::class)]
#[CoversClass(WpdbSqlDialect::class)]
#[CoversClass(WpDbDeltaSchemaBuilderAdapter::class)]
final class DoubledTablePrefixIntegrationTest extends TestCase
{
    private const string PLUGIN_PREFIX = 'middaglib_it_';

    private wpdb $wpdb;

    /** @var list<array{0: string, 1: string}> each `doing_it_wrong_run` as [function, message] */
    private array $reports = [];

    private string $doubled;

    protected function setUp(): void
    {
        parent::setUp();

        $wpdb = $GLOBALS['wpdb'];
        self::assertInstanceOf(wpdb::class, $wpdb);
        $this->wpdb = $wpdb;
        $this->doubled = $wpdb->prefix . self::PLUGIN_PREFIX . 'doubled';

        add_action('doing_it_wrong_run', [$this, 'record'], 10, 2);
        // The report itself is what the test reads; WP_DEBUG would print it too.
        add_filter('doing_it_wrong_trigger_error', '__return_false');
        $this->dropTable();
    }

    protected function tearDown(): void
    {
        remove_action('doing_it_wrong_run', [$this, 'record'], 10);
        remove_filter('doing_it_wrong_trigger_error', '__return_false');
        $this->dropTable();
        parent::tearDown();
    }

    public function record(string $function, string $message): void
    {
        $this->reports[] = [$function, $message];
    }

    #[Test]
    public function everyPathReportsADoubledPrefixOnce(): void
    {
        $twice = $this->wpdb->prefix . self::PLUGIN_PREFIX . $this->doubled;

        // The schema adapter creates the table under the doubled name.
        $builder = new SchemaBuilder();
        $schema = new WpDbDeltaSchemaBuilderAdapter($this->wpdb, new WpTableNames($this->wpdb, self::PLUGIN_PREFIX), $builder);
        $schema->createTable([
            'name' => $this->doubled,
            'columns' => [
                ['name' => 'id', 'type' => 'bigint', 'notnull' => true, 'sequence' => true],
                ['name' => 'label', 'type' => 'char', 'length' => 20, 'notnull' => true, 'default' => ''],
            ],
            'keys' => [],
            'indexes' => [],
        ]);
        self::assertSame($twice, $this->wpdb->get_var($this->wpdb->prepare('SHOW TABLES LIKE %s', $this->wpdb->esc_like($twice))));
        self::assertCount(1, $this->reports, 'the schema adapter reports once, however often it builds the name');

        // The record helpers and the dialect, each on its own instance.
        $connection = new WpdbConnectionAdapter($this->wpdb, new WpTableNames($this->wpdb, self::PLUGIN_PREFIX));
        $connection->insert($this->doubled, ['label' => 'kept']);
        $connection->insert($this->doubled, ['label' => 'again']);
        self::assertSame('kept', $connection->find($this->doubled, ['label' => 'kept'])['label'] ?? null);
        self::assertCount(2, $this->reports, 'the record helpers report once');

        $dialect = new WpdbSqlDialect(new WpTableNames($this->wpdb, self::PLUGIN_PREFIX));
        self::assertSame($twice, $dialect->table($this->doubled));
        self::assertSame($twice, $dialect->table($this->doubled));
        self::assertCount(3, $this->reports, 'the dialect reports once');

        foreach ($this->reports as [$function, $message]) {
            self::assertSame(WpTableNames::class . '::physical', $function);
            self::assertStringContainsString(sprintf('"%s" already starts with the table prefix "%s"', $this->doubled, $this->wpdb->prefix . self::PLUGIN_PREFIX), $message);
            self::assertStringContainsString('Pass the logical name "doubled"', $message);
        }

        // A logical name is never reported.
        $dialect->table('doubled');
        self::assertCount(3, $this->reports);
    }

    private function dropTable(): void
    {
        $this->wpdb->query(sprintf('DROP TABLE IF EXISTS `%s`', $this->wpdb->prefix . self::PLUGIN_PREFIX . $this->doubled));
    }
}
