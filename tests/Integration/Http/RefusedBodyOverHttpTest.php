<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http;

use Middag\WordPress\Tests\Integration\Http\Fixture\RestFixtureKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WP_User;

/**
 * Over real HTTP, on a server with a small `post_max_size`: the status of a
 * REST route says why it refused the body of a request.
 *
 * @internal
 */
final class RefusedBodyOverHttpTest extends TestCase
{
    private const int LIMIT = 1024;

    /** @var null|resource */
    private static $server;

    private static int $port = 0;

    private static string $token = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::admin()->add_cap(RestFixtureKernel::CAPABILITIES['items.edit']);

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        self::$port = (int) substr($name, (int) strrpos($name, ':') + 1);
        self::$token = bin2hex(random_bytes(16));

        $server = proc_open(
            [PHP_BINARY, '-d', 'post_max_size=' . self::LIMIT, '-d', 'display_errors=0', '-d', 'display_startup_errors=0', '-S', '127.0.0.1:' . self::$port, __DIR__ . '/Fixture/rest-server.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            [...getenv(), RestFixtureKernel::BEARER_TOKEN_ENV => self::$token],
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
        self::admin()->remove_cap(RestFixtureKernel::CAPABILITIES['items.edit']);
        parent::tearDownAfterClass();
    }

    #[Test]
    #[DataProvider('bodies')]
    public function theStatusSaysWhyTheBodyWasRefused(string $type, string $body, int $status): void
    {
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => implode("\r\n", ['Host: localhost', 'Authorization: Bearer ' . self::$token, 'Content-Type: ' . $type]),
            'content' => $body,
            'ignore_errors' => true,
            'timeout' => 20,
        ]]);
        $answer = file_get_contents('http://127.0.0.1:' . self::$port . '/?rest_route=' . rawurlencode('/' . RestFixtureKernel::COMPONENT . '/v1/items'), false, $context);
        $lines = \function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : $http_response_header;
        self::assertNotSame([], $lines, 'No response from the php -S server.');

        self::assertSame($status, (int) (explode(' ', $lines[0])[1] ?? 0), (string) $answer);
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function bodies(): iterable
    {
        $form = 'application/x-www-form-urlencoded';
        $long = str_repeat('x', 2 * self::LIMIT);

        yield 'a form' => [$form, 'name=a', 200];

        yield 'a form over the limit' => [$form, 'name=' . $long, 413];

        yield 'JSON' => ['application/json', '{"name":"a"}', 200];

        // The server of PHP 8.6 refuses it before the script; a real one gives it whole.
        yield 'JSON over the limit' => ['application/json', '{"name":"a","other":"' . $long . '"}', PHP_VERSION_ID >= 80600 ? 413 : 200];

        yield 'broken JSON' => ['application/json', '{"name":', 400];

        yield 'XML' => ['application/xml', '<name>a</name>', 415];
    }

    private static function admin(): WP_User
    {
        $admin = get_user_by('login', 'admin');
        self::assertInstanceOf(WP_User::class, $admin);

        return $admin;
    }
}
