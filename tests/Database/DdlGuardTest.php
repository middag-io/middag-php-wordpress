<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Database;

use Closure;
use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\WordPress\Bus\WpMessengerUninstaller;
use Middag\WordPress\Database\DdlGuard;
use Middag\WordPress\Database\Schema\WpDbDeltaSchemaBuilderAdapter;
use Middag\WordPress\Database\Schema\WpSchemaUpgrader;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Exception\WpTransactionOpenException;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Tests\Database\Schema\FakeSchemaWpdb;
use Middag\WordPress\Tests\Database\Schema\Fixtures\WidgetsSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every way of the library that changes a table asks first whether a
 * transaction is open: the server would save it, the one of another plugin too.
 *
 * @internal
 */
final class DdlGuardTest extends TestCase
{
    private FakeSchemaWpdb $wpdb;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../stubs/wp-schema-stubs.php';
        $GLOBALS['__wp_test_options'] = [];
        $GLOBALS['__wp_test_dbdelta'] = [];
        $GLOBALS['__wp_test_dbdelta_messages'] = [];
        $this->wpdb = new FakeSchemaWpdb();
        $this->wpdb->tables = ['wp_acme_widgets' => ['columns' => ['id', 'name'], 'indexes' => ['by_name' => ['name']]]];
        $GLOBALS['wpdb'] = $this->wpdb;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb'], $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_option_autoload'], $GLOBALS['__wp_test_dbdelta'], $GLOBALS['__wp_test_dbdelta_messages'], $GLOBALS['__wp_test_named_lock']);
    }

    /** @param Closure(FakeSchemaWpdb): mixed $ddl */
    #[Test]
    #[DataProvider('ways')]
    public function itIsRefusedAndNothingIsSent(Closure $ddl): void
    {
        foreach ([(object) ['version' => 2, 'depth' => 1, 'ended' => false], (object) ['version' => 9, 'depth' => 1, 'ended' => false], (object) ['version' => 9], 'x'] as $state) {
            $this->wpdb->middaglib_transaction_state = $state;
            $this->wpdb->sent = [];

            try {
                $ddl($this->wpdb);
                self::fail('A change of the tables was sent with ' . json_encode($state));
            } catch (WpTransactionOpenException $refused) {
                self::assertInstanceOf(MiddagPersistenceException::class, $refused);
                self::assertStringContainsString('of this plugin or of another one', $refused->getMessage());
            }

            // dbDelta() with `execute` off only reads.
            self::assertSame([], array_filter($GLOBALS['__wp_test_dbdelta'], static fn (array $run): bool => $run['execute']));
            self::assertSame([], array_values(array_filter($this->wpdb->sent, static fn (string $sql): bool => preg_match('/^(CREATE|ALTER|DROP|INSERT)/', $sql) === 1)));
        }
    }

    /** @param Closure(FakeSchemaWpdb): mixed $ddl */
    #[Test]
    #[DataProvider('ways')]
    public function itIsSentWhenNothingIsOpen(Closure $ddl): void
    {
        $this->wpdb->middaglib_transaction_state = (object) ['version' => 1, 'depth' => 0, 'ended' => true];

        $ddl($this->wpdb);

        $sent = [...array_filter($GLOBALS['__wp_test_dbdelta'], static fn (array $run): bool => $run['execute']), ...preg_grep('/^(CREATE|ALTER|DROP)/', $this->wpdb->sent)];
        self::assertNotSame([], $sent);
    }

    /** @return iterable<string, array{Closure(FakeSchemaWpdb): mixed}> */
    public static function ways(): iterable
    {
        $adapter = static fn (FakeSchemaWpdb $wpdb): WpDbDeltaSchemaBuilderAdapter => new WpDbDeltaSchemaBuilderAdapter($wpdb, new WpTableNames($wpdb, 'acme_'), (new SchemaBuilder())->loadFromClasses([WidgetsSchema::class]));
        $upgrader = static fn (): WpSchemaUpgrader => WpSchemaUpgrader::forPlugin(new WpPluginOptions('/p/acme/acme.php', 'acme', 'acme_', 1, failureTable: true), [WidgetsSchema::class]);

        yield 'dbDelta' => [static fn (FakeSchemaWpdb $wpdb): mixed => $adapter($wpdb)->addIndex('widgets', ['name' => 'by_name', 'fields' => ['name'], 'unique' => false])];

        yield 'dropTable' => [static fn (FakeSchemaWpdb $wpdb): mixed => $adapter($wpdb)->dropTable('widgets')];

        yield 'dropColumn' => [static fn (FakeSchemaWpdb $wpdb): mixed => $adapter($wpdb)->dropColumn('widgets', 'name')];

        yield 'dropIndex' => [static fn (FakeSchemaWpdb $wpdb): mixed => $adapter($wpdb)->dropIndex('widgets', 'by_name', ['name'])];

        yield 'the failure table' => [static function (FakeSchemaWpdb $wpdb) use ($upgrader): void {
            $wpdb->tables['wp_acme_messenger_failures'] = ['columns' => [], 'indexes' => []];
            $upgrader()->ensureFailureTable();
        }];

        yield 'the removal of the failure table' => [static fn (): mixed => WpMessengerUninstaller::uninstall('acme', 'acme_messenger_failures', 'acme_')];
    }

    /** It is refused before the lock, so it wrote nothing and the next one does it whole. */
    #[Test]
    public function anUpgradeIsRefusedBeforeItsLock(): void
    {
        $this->wpdb->middaglib_transaction_state = (object) ['version' => 2, 'depth' => 1, 'ended' => false];
        $upgrader = WpSchemaUpgrader::forPlugin(new WpPluginOptions('/p/acme/acme.php', 'acme', 'acme_', 1), [WidgetsSchema::class]);

        try {
            $upgrader->run();
            self::fail('The upgrade ran.');
        } catch (WpTransactionOpenException $refused) {
            self::assertTrue($refused->nothingDone);
        }

        self::assertSame([], $this->wpdb->sent);
        self::assertSame([], $GLOBALS['__wp_test_options']);
        self::assertSame([], $GLOBALS['__wp_test_dbdelta']);

        $this->wpdb->middaglib_transaction_state->depth = 0;
        $upgrader->run();
        self::assertNotSame([], $GLOBALS['__wp_test_dbdelta']);
        self::assertFalse($upgrader->isBehind());
    }

    #[Test]
    public function nothingIsAskedWhenNoCopyKeepsAState(): void
    {
        DdlGuard::look($this->wpdb, 'acme_', 'The test');

        self::assertSame([], $this->wpdb->calls);
    }
}
