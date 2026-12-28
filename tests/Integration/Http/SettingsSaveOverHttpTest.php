<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http;

use Middag\WordPress\Tests\Integration\Http\Fixture\RestFixtureKernel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WP_Session_Tokens;

/**
 * WP-008, over real HTTP: `wp-admin/options.php` saves a plugin's settings
 * group with the plugin's capability, and only the plugin's own options.
 * A user who holds only that capability posts `default_role=administrator`
 * and `users_can_register=1` with the group: register() refused the fields
 * named after those options, so options.php does not save them.
 *
 * @internal
 */
final class SettingsSaveOverHttpTest extends TestCase
{
    /** @var null|resource */
    private static $server;

    private static int $port = 0;

    private static int $editor = 0;

    /** @var array<string, mixed> */
    private static array $saved = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        foreach (['default_role', 'users_can_register', 'rest_fixture_name', 'rest_fixture_secret'] as $option) {
            self::$saved[$option] = get_option($option);
        }

        $id = wp_insert_user(['user_login' => 'settings-editor-' . bin2hex(random_bytes(3)), 'user_pass' => wp_generate_password(24), 'role' => 'subscriber']);
        self::assertIsInt($id);
        self::$editor = $id;
        $user = get_user_by('id', $id);
        self::assertNotFalse($user);
        $user->add_cap(RestFixtureKernel::CAPABILITIES['items.edit']);

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        self::$port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/Fixture/settings-server.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        self::assertIsResource($server);
        self::$server = $server;

        for ($i = 0; $i < 100; ++$i) {
            $probe = @fsockopen('127.0.0.1', self::$port, $errno, $error, 0.1);

            if (\is_resource($probe)) {
                fclose($probe);

                return;
            }

            usleep(50_000);
        }

        throw new RuntimeException('The php -S server of the suite did not start.');
    }

    public static function tearDownAfterClass(): void
    {
        if (\is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }

        self::$server = null;

        foreach (self::$saved as $option => $value) {
            $value === false ? delete_option($option) : update_option($option, $value);
        }

        if (self::$editor > 0) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
            wp_delete_user(self::$editor);
        }

        parent::tearDownAfterClass();
    }

    #[Test]
    public function thePluginCapabilitySavesOnlyThePluginOptions(): void
    {
        update_option('default_role', 'subscriber');
        update_option('users_can_register', '0');

        [$status, $response] = $this->save([
            'rest_fixture_name' => 'saved by the plugin capability',
            'default_role' => 'administrator',
            'users_can_register' => '1',
        ]);

        // options.php saved the group and redirected back to the page.
        self::assertSame(302, $status, $response);
        self::assertSame('saved by the plugin capability', $this->stored('rest_fixture_name'));

        // The options of WordPress posted with the group are not saved.
        self::assertSame('subscriber', $this->stored('default_role'));
        self::assertSame('0', $this->stored('users_can_register'));
    }

    #[Test]
    public function aPasswordLeftBlankKeepsTheStoredOne(): void
    {
        update_option('rest_fixture_secret', 'first');

        self::assertSame(302, $this->save(['rest_fixture_name' => 'x', 'rest_fixture_secret' => ['typed' => '']])[0]);
        self::assertSame('first', $this->stored('rest_fixture_secret'));

        self::assertSame(302, $this->save(['rest_fixture_name' => 'x', 'rest_fixture_secret' => ['typed' => 'second']])[0]);
        self::assertSame('second', $this->stored('rest_fixture_secret'));

        self::assertSame(302, $this->save(['rest_fixture_name' => 'x', 'rest_fixture_secret' => ['typed' => '', 'remove' => '1']])[0]);
        wp_cache_flush();
        self::assertSame('', get_option('rest_fixture_secret'));

        // The first save of an option passes twice through its sanitizer.
        delete_option('rest_fixture_secret');
        self::assertSame(302, $this->save(['rest_fixture_name' => 'x', 'rest_fixture_secret' => ['typed' => 'third']])[0]);
        self::assertSame('third', $this->stored('rest_fixture_secret'));
    }

    /**
     * Posts the settings form of the plugin as its editor.
     *
     * @param array<string, mixed> $fields
     *
     * @return array{0: int, 1: string}
     */
    private function save(array $fields): array
    {
        $expiration = time() + 3600;
        $token = WP_Session_Tokens::get_instance(self::$editor)->create($expiration);
        $loggedIn = wp_generate_auth_cookie(self::$editor, $expiration, 'logged_in', $token);
        $auth = wp_generate_auth_cookie(self::$editor, $expiration, 'auth', $token);

        // The nonce of options.php for the group, as the settings page renders it.
        $previous = $_COOKIE[LOGGED_IN_COOKIE] ?? null;
        $_COOKIE[LOGGED_IN_COOKIE] = $loggedIn;
        wp_set_current_user(self::$editor);

        try {
            $nonce = wp_create_nonce('rest_fixture_settings-options');
        } finally {
            wp_set_current_user(0);

            if ($previous === null) {
                unset($_COOKIE[LOGGED_IN_COOKIE]);
            } else {
                $_COOKIE[LOGGED_IN_COOKIE] = $previous;
            }
        }

        $body = http_build_query([
            'option_page' => 'rest_fixture_settings',
            'action' => 'update',
            '_wpnonce' => $nonce,
            '_wp_http_referer' => '/wp-admin/options-general.php?page=rest-fixture-settings',
        ] + $fields);
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => implode("\r\n", [
                'Host: localhost',
                'Content-Type: application/x-www-form-urlencoded',
                'Cookie: ' . AUTH_COOKIE . '=' . rawurlencode($auth) . '; ' . LOGGED_IN_COOKIE . '=' . rawurlencode($loggedIn),
            ]),
            'content' => $body,
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 20,
        ]]);
        $response = file_get_contents('http://127.0.0.1:' . self::$port . '/wp-admin/options.php', false, $context);
        $lines = \function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : $http_response_header;
        self::assertNotSame([], $lines, 'No response from the php -S server.');

        return [(int) (explode(' ', $lines[0])[1] ?? 0), strip_tags(\is_string($response) ? substr($response, 0, 3000) : '')];
    }

    /** Null for an empty text too, as `get_var()` answers it. */
    private function stored(string $option): ?string
    {
        global $wpdb;

        $value = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option));

        return \is_string($value) ? $value : null;
    }
}
