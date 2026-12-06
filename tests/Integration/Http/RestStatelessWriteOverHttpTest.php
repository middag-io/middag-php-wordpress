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

use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Tests\Integration\Http\Fixture\RestFixtureKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WP_Application_Passwords;
use WP_User;

/**
 * WP-004 and WP-008, over real HTTP: a write authenticated by an application
 * password, with no login cookie and no `X-WP-Nonce`, is refused with 403
 * `csrf_token_mismatch`. The adapter tells such a request apart as
 * stateless, but no session storage of the host is wired yet (WP-013), so
 * the stateless exemption of the CSRF check never applies: the write fails
 * closed. A read by the same credential is granted. When WP-013 wires the
 * session storage, this test changes with it.
 *
 * @internal
 */
#[CoversClass(WpRestKernel::class)]
#[CoversClass(WpAuthenticator::class)]
final class RestStatelessWriteOverHttpTest extends TestCase
{
    private const string NS = '/' . RestFixtureKernel::COMPONENT . '/v1';

    /** @var null|resource */
    private static $server;

    private static int $port = 0;

    private static string $password = '';

    private static string $uuid = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $admin = get_user_by('login', 'admin');
        self::assertInstanceOf(WP_User::class, $admin);

        foreach (RestFixtureKernel::CAPABILITIES as $capability) {
            $admin->add_cap($capability);
        }

        [$password, $item] = WP_Application_Passwords::create_new_application_password($admin->ID, ['name' => 'stateless-write-suite']);
        self::$password = $password;
        self::$uuid = $item['uuid'];

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        self::$port = (int) substr($name, (int) strrpos($name, ':') + 1);

        // Application passwords need HTTPS or a local environment.
        $server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/Fixture/rest-server.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            [...getenv(), 'WP_ENVIRONMENT_TYPE' => 'local'],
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

        $admin = get_user_by('login', 'admin');

        if ($admin instanceof WP_User) {
            foreach (RestFixtureKernel::CAPABILITIES as $capability) {
                $admin->remove_cap($capability);
            }

            if (self::$uuid !== '') {
                WP_Application_Passwords::delete_application_password($admin->ID, self::$uuid);
            }
        }

        parent::tearDownAfterClass();
    }

    #[Test]
    public function anApplicationPasswordWriteIsRefusedAsACsrfMismatchUntilTheSessionStorageIsWired(): void
    {
        $basic = 'Authorization: Basic ' . base64_encode('admin:' . self::$password);

        // The credential authenticates: a read is granted.
        [$status] = $this->request('GET', self::NS . '/items/5', [$basic]);
        self::assertSame(200, $status);

        // A wrong password authenticates nobody.
        [$status, $body] = $this->request('GET', self::NS . '/items/5', ['Authorization: Basic ' . base64_encode('admin:wrong')]);
        self::assertSame(401, $status);
        self::assertSame('unauthorized', json_decode($body, true)['code'] ?? null);

        // The write fails closed: no nonce, no stateless exemption yet.
        [$status, $body] = $this->request('POST', self::NS . '/items', [$basic, 'Content-Type: application/json'], '{"name":"x"}');
        self::assertSame(403, $status);
        self::assertSame('csrf_token_mismatch', json_decode($body, true)['code'] ?? null);
    }

    /**
     * @param list<string> $headers
     *
     * @return array{0: int, 1: string}
     */
    private function request(string $method, string $route, array $headers, string $content = ''): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", ['Host: localhost', ...$headers]),
            'content' => $content,
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 20,
        ]]);
        $body = file_get_contents('http://127.0.0.1:' . self::$port . '/?rest_route=' . rawurlencode($route), false, $context);
        $lines = \function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : $http_response_header;
        self::assertNotSame([], $lines, 'No response from the php -S server.');

        return [(int) (explode(' ', $lines[0])[1] ?? 0), \is_string($body) ? $body : ''];
    }
}
