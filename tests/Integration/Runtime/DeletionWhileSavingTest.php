<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Runtime;

use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Integration\Runtime\Fixture\DeletedKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * An administrator deletes a plugin while another one saves: what WordPress shows
 * in the list of plugins and in a common page, that nothing was removed, and
 * that the next deletion removes all.
 *
 * @internal
 */
final class DeletionWhileSavingTest extends AdministrationOverHttpTestCase
{
    protected function setUp(): void
    {
        $directory = \dirname(WP_PLUGIN_DIR . '/' . DeletedKernel::PLUGIN);

        if (!is_dir($directory)) {
            mkdir($directory);
        }

        file_put_contents(WP_PLUGIN_DIR . '/' . DeletedKernel::PLUGIN, "<?php\n/* Plugin Name: Deleted */\n");
        file_put_contents($directory . '/uninstall.php', '<?php ' . DeletedKernel::class . "::uninstall();\n");
        WpKernel::resetAll();
        wp_cache_flush();
        DeletedKernel::activate();
        self::assertSame([true, true, true], $this->left());
    }

    protected function tearDown(): void
    {
        wp_cache_flush();
        DeletedKernel::uninstall();
        $directory = \dirname(WP_PLUGIN_DIR . '/' . DeletedKernel::PLUGIN);

        if (is_dir($directory)) {
            array_map(unlink(...), glob($directory . '/*') ?: []);
            rmdir($directory);
        }

        WpKernel::resetAll();
    }

    #[Test]
    #[DataProvider('transactions')]
    public function theListOfPluginsShowsTheReasonInTheRowOfThePlugin(string $saving): void
    {
        $fields = ['action' => 'delete-plugin', 'slug' => 'deleted', 'plugin' => DeletedKernel::PLUGIN, '_ajax_nonce' => $this->nonce('updates')];

        [$status, $body] = $this->post('/wp-admin/admin-ajax.php?saving=' . $saving, $fields);
        $answer = json_decode($body, true);

        self::assertSame(200, $status, $body);
        self::assertFalse($answer['success'] ?? null, $body);
        // The script of WordPress finds the row by `plugin` and shows `errorMessage` there.
        self::assertSame(DeletedKernel::PLUGIN, $answer['data']['plugin'] ?? null);
        self::assertStringContainsString('another plugin was saving at that moment. Nothing was removed. Try again.', $answer['data']['errorMessage'] ?? '');
        self::assertSame([true, true, true], $this->left());

        [, $body] = $this->post('/wp-admin/admin-ajax.php', $fields);

        self::assertTrue(json_decode($body, true)['success'] ?? null, $body);
        self::assertSame([false, false, false], $this->left());
    }

    #[Test]
    #[DataProvider('transactions')]
    public function aCommonPageShowsTheReasonWithALinkBack(string $saving): void
    {
        $fields = ['action' => 'delete-selected', 'verify-delete' => '1', 'checked[]' => DeletedKernel::PLUGIN, '_wpnonce' => $this->nonce('bulk-plugins')];

        [$status, $body] = $this->post('/wp-admin/plugins.php?saving=' . $saving, $fields);

        self::assertSame(409, $status, $body);
        self::assertStringContainsString('another plugin was saving at that moment. Nothing was removed. Try again.', $body);
        self::assertStringContainsString('history.back()', $body);
        self::assertSame([true, true, true], $this->left());

        [$status] = $this->post('/wp-admin/plugins.php', $fields);

        self::assertSame(302, $status);
        self::assertSame([false, false, false], $this->left());
    }

    /** @return iterable<string, array{string}> */
    public static function transactions(): iterable
    {
        yield 'of a plugin with the library' => ['1'];

        yield 'opened straight through $wpdb' => ['direct'];
    }

    /** @return array{bool, bool, bool} the files, the table of the plugin and the one of its messages */
    private function left(): array
    {
        global $wpdb;

        clearstatcache();
        $table = static fn (string $name): bool => $wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}{$name}'") !== null;

        return [is_file(WP_PLUGIN_DIR . '/' . DeletedKernel::PLUGIN), $table('mdel_notes'), $table('mdel_messenger_failures')];
    }

    private function nonce(string $action): string
    {
        return (string) file_get_contents('http://127.0.0.1:' . self::$port . '/nonce?of=' . $action);
    }

    /**
     * @param array<string, string> $fields
     *
     * @return array{int, string}
     */
    private function post(string $uri, array $fields): array
    {
        $context = stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: application/x-www-form-urlencoded', 'content' => http_build_query($fields), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 60]]);
        $body = (string) file_get_contents('http://127.0.0.1:' . self::$port . $uri, false, $context);
        $lines = \function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : $http_response_header;

        return [(int) (explode(' ', $lines[0] ?? '')[1] ?? 0), $body];
    }
}
