<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\WpUnitTestCase;

use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Integration\Runtime\Fixture\DeletedKernel;
use WP_UnitTestCase;

/**
 * A plugin installed and activated inside a test of `WP_UnitTestCase`, which
 * turns `autocommit` off, opens a transaction before each test and undoes it
 * after it.
 *
 * @internal
 *
 * @coversNothing
 */
final class PluginInWpUnitTestCaseTest extends WP_UnitTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        $directory = dirname(WP_PLUGIN_DIR . '/' . DeletedKernel::PLUGIN);

        if (!is_dir($directory)) {
            mkdir($directory);
        }

        $kernel = '\\' . DeletedKernel::class;
        file_put_contents(WP_PLUGIN_DIR . '/' . DeletedKernel::PLUGIN, "<?php\n/* Plugin Name: Deleted */\n");
        file_put_contents($directory . '/uninstall.php', "<?php {$kernel}::uninstall();\n");
        // Not in the file of the plugin: WordPress includes it once in the
        // process, and undoes the hooks after each test.
        register_activation_hook(WP_PLUGIN_DIR . '/' . DeletedKernel::PLUGIN, [DeletedKernel::class, 'activate']);
        WpKernel::resetAll();
    }

    public function tear_down(): void
    {
        parent::tear_down();
        $directory = dirname(WP_PLUGIN_DIR . '/' . DeletedKernel::PLUGIN);

        if (is_dir($directory)) {
            array_map('unlink', glob($directory . '/*') ?: []);
            rmdir($directory);
        }
    }

    /** @dataProvider twice */
    public function test_the_plugin_is_installed_activated_and_saves(): void
    {
        global $wpdb;

        self::assertSame('0', $wpdb->get_var('SELECT @@autocommit'));
        self::assertNull(activate_plugin(DeletedKernel::PLUGIN));
        self::assertTrue(is_plugin_active(DeletedKernel::PLUGIN));
        self::assertSame('1', (string) get_option('mdel_schema_version'));

        $connection = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'mdel_'));
        self::assertSame('0', $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}mdel_notes"), 'the rows of the test before are gone');
        $connection->transaction(static function (WpdbConnectionAdapter $connection): void {
            $connection->insert('notes', ['title' => 'one']);
        });
        self::assertSame('1', $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}mdel_notes"));
        self::assertSame('', $wpdb->last_error);
    }

    /** @return array<string, array{}> the second one starts with nothing of the first */
    public static function twice(): array
    {
        return ['once' => [], 'again' => []];
    }

    public function test_the_plugin_is_deleted(): void
    {
        self::assertNull(activate_plugin(DeletedKernel::PLUGIN));
        deactivate_plugins(DeletedKernel::PLUGIN);

        self::assertTrue(delete_plugins([DeletedKernel::PLUGIN]));
        self::assertFileDoesNotExist(WP_PLUGIN_DIR . '/' . DeletedKernel::PLUGIN);
    }
}
