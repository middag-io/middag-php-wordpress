<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Session;

use Middag\WordPress\Tests\Integration\Http\Session\Fixture\OtherSessionKernel;
use Middag\WordPress\Tests\Integration\Http\Session\Fixture\SessionFixtureKernel;
use RuntimeException;
use WP_Session_Tokens;

/**
 * The session over real HTTP: a `php -S` server serves the suite's WordPress
 * with two plugins ({@see SessionFixtureKernel},
 * {@see OtherSessionKernel}) and the test is the browser, with a
 * cookie jar of its own. The headers and cookies read here are the ones PHP
 * sent.
 */
abstract class SessionHttpTestCase extends SessionTestCase
{
    /** The password of the suite's users, for wp-login.php. */
    protected const string PASSWORD = 'session-suite-password';

    /** @var array<string, string> name => value */
    protected array $jar = [];

    /** @var null|resource */
    private static $server;

    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        foreach (self::$users as $id) {
            wp_set_password(self::PASSWORD, $id);
        }

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        self::$port = (int) substr($name, (int) strrpos($name, ':') + 1);

        // SESSION_SERVER_LOG names a file for the server's output when a test needs debugging.
        $log = getenv('SESSION_SERVER_LOG');
        $server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/Fixture/session-server.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', \is_string($log) && $log !== '' ? $log : '/dev/null', 'a']],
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

        throw new RuntimeException('The php -S server of the session suite did not start.');
    }

    public static function tearDownAfterClass(): void
    {
        if (\is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }

        self::$server = null;
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->jar = [];
    }

    /**
     * One request with the jar; the jar takes the cookies of the answer.
     *
     * @param array<string, string> $form    an urlencoded body
     * @param list<string>          $headers
     *
     * @return array{status: int, headers: array<string, list<string>>, cookies: array<string, string>, body: string}
     */
    protected function http(string $method, string $path, array $form = [], array $headers = []): array
    {
        $lines = ['Host: localhost', 'Origin: http://localhost'];

        if ($this->jar !== []) {
            $lines[] = 'Cookie: ' . implode('; ', array_map(
                static fn (string $name, string $value): string => $name . '=' . rawurlencode($value),
                array_keys($this->jar),
                $this->jar,
            ));
        }

        if ($form !== []) {
            $lines[] = 'Content-Type: application/x-www-form-urlencoded';
        }

        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", [...$lines, ...$headers]),
            'content' => http_build_query($form),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 20,
        ]]);

        $body = file_get_contents('http://127.0.0.1:' . self::$port . $path, false, $context);
        $raw = \function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : $http_response_header;
        self::assertNotSame([], $raw, 'No response from the php -S server.');

        $headers = [];
        $cookies = [];

        foreach (\array_slice($raw, 1) as $line) {
            [$name, $value] = array_map(trim(...), explode(':', $line, 2) + [1 => '']);
            $headers[strtolower($name)][] = $value;

            if (strtolower($name) === 'set-cookie') {
                $cookie = $this->parseCookie($value);
                $cookies[$cookie['name']] = $value;

                if ($cookie['deleted']) {
                    unset($this->jar[$cookie['name']]);
                } else {
                    $this->jar[$cookie['name']] = $cookie['value'];
                }
            }
        }

        return ['status' => (int) (explode(' ', $raw[0])[1] ?? 0), 'headers' => $headers, 'cookies' => $cookies, 'body' => \is_string($body) ? $body : ''];
    }

    /**
     * A page of a plugin: `fixture`, `other` or `both`.
     *
     * @param array<string, string> $form
     *
     * @return array{status: int, headers: array<string, list<string>>, cookies: array<string, string>, body: string}
     */
    protected function page(string $plugin, string $method, string $path, array $form = []): array
    {
        return $this->http($method, '/session/' . $plugin . $path, $form);
    }

    /**
     * The `flash`, `errors` and `csrfToken` a plugin's page shared.
     *
     * @return array<string, mixed>
     */
    protected function shared(string $plugin = 'fixture'): array
    {
        $response = $this->http('GET', '/session/' . $plugin . '/page', headers: ['X-Inertia: true']);
        self::assertSame(200, $response['status'], $response['body']);
        $props = json_decode($response['body'], true)['props'] ?? null;
        self::assertIsArray($props);

        return $props;
    }

    /**
     * Posts a flash message through a plugin's page, with the plugin's nonce.
     */
    protected function flashThrough(string $plugin, string $text): void
    {
        $response = $this->page($plugin, 'POST', '/flash', ['text' => $text, '_wpnonce' => $this->nonce($plugin)]);
        self::assertSame(303, $response['status'], $response['body']);
    }

    /**
     * The page nonce of a plugin for the browser of the jar, computed here
     * as WordPress computes it for the same user and session token: reading
     * a page to get it would read the flash too.
     */
    protected function nonce(string $plugin = 'fixture'): string
    {
        $component = $plugin === 'other' ? OtherSessionKernel::COMPONENT : SessionFixtureKernel::COMPONENT;
        // The server may have written the user's session tokens.
        wp_cache_flush();
        $cookie = $this->jar[LOGGED_IN_COOKIE] ?? null;
        $userId = \is_string($cookie) ? wp_validate_auth_cookie($cookie, 'logged_in') : false;

        if (\is_string($cookie) && \is_int($userId)) {
            $_COOKIE[LOGGED_IN_COOKIE] = $cookie;
        }

        wp_set_current_user(\is_int($userId) ? $userId : 0);
        $nonce = wp_create_nonce($component . ':' . str_replace('-', '_', $component));
        $this->signOut();

        return $nonce;
    }

    /**
     * Logs the browser in through wp-login.php.
     *
     * @return array{status: int, headers: array<string, list<string>>, cookies: array<string, string>, body: string}
     */
    protected function logInOverHttp(string $name): array
    {
        $user = get_user_by('id', self::$users[$name]);
        self::assertNotFalse($user);
        $this->jar[TEST_COOKIE] = 'WP Cookie check';
        $response = $this->http('POST', '/wp-login.php', ['log' => $user->user_login, 'pwd' => self::PASSWORD, 'testcookie' => '1']);
        self::assertSame(302, $response['status'], 'wp-login.php accepts the password.');
        self::assertArrayHasKey(LOGGED_IN_COOKIE, $this->jar);

        return $response;
    }

    /**
     * The jar carries a logged-in cookie of a new session token. Returns the token.
     */
    protected function logInJar(string $name): string
    {
        $id = self::$users[$name];
        $expiration = time() + DAY_IN_SECONDS;
        $token = WP_Session_Tokens::get_instance($id)->create($expiration);
        $this->jar[LOGGED_IN_COOKIE] = wp_generate_auth_cookie($id, $expiration, 'logged_in', $token);

        return $token;
    }

    /**
     * The Set-Cookie line of a name, or null.
     *
     * @param array{cookies: array<string, string>} $response
     */
    protected function setCookie(array $response, string $name): ?string
    {
        return $response['cookies'][$name] ?? null;
    }

    /**
     * @return array{name: string, value: string, deleted: bool}
     */
    private function parseCookie(string $line): array
    {
        $parts = array_map(trim(...), explode(';', $line));
        [$name, $value] = explode('=', array_shift($parts), 2) + [1 => ''];
        $value = rawurldecode($value);
        $deleted = $value === '' || $value === 'deleted' || trim($value) === '';

        foreach ($parts as $part) {
            if (stripos($part, 'max-age=') === 0 && (int) substr($part, 8) <= 0) {
                $deleted = true;
            }

            if (stripos($part, 'expires=') === 0 && strtotime(substr($part, 8)) < time()) {
                $deleted = true;
            }
        }

        return ['name' => $name, 'value' => $value, 'deleted' => $deleted];
    }
}
