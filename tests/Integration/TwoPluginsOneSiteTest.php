<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration;

use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Integration\Http\Fixture\FrontFixtureKernel;
use Middag\WordPress\Tests\Integration\Http\Fixture\RestFixtureKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * WP-011, two plugins in one site: a real WordPress, served over HTTP by
 * `php -S`, with the front fixture plugin and the REST fixture plugin active
 * at once. Each request is served by the plugin whose handler WordPress
 * dispatched, with its own routes, and neither plugin's answer carries the
 * other's.
 *
 * @internal
 */
#[CoversClass(WpKernel::class)]
final class TwoPluginsOneSiteTest extends TestCase
{
    /** @var null|resource */
    private static $server;

    private static int $port = 0;

    private static mixed $permalinks = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$permalinks = get_option('permalink_structure');
        update_option('permalink_structure', '/%postname%/');
        delete_option(FrontFixtureKernel::COMPONENT . '_rewrite_fingerprint');

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        self::$port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/Http/Fixture/two-plugins-server.php'],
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
        update_option('permalink_structure', self::$permalinks);
        delete_option(FrontFixtureKernel::COMPONENT . '_rewrite_fingerprint');
        parent::tearDownAfterClass();
    }

    #[Test]
    public function bothPluginsServeAPageAndARestRouteInOneSite(): void
    {
        // The front plugin serves its page; the REST plugin, active too, adds nothing to it.
        [$status, $headers, $body] = $this->request('/front-it/welcome');
        self::assertSame(200, $status);
        self::assertSame('welcome', $body);
        self::assertArrayNotHasKey('x-two-plugins-serving', $headers, 'no REST dispatch ran in a page request');

        // The REST plugin serves its route; the front plugin, active too, does not take it over.
        [$status, $headers, $body] = $this->request('/?rest_route=' . rawurlencode('/' . RestFixtureKernel::COMPONENT . '/v1/ping'));
        self::assertSame(200, $status, $body);
        self::assertSame(['pong' => true], json_decode($body, true));
        self::assertSame(RestFixtureKernel::COMPONENT, $headers['x-two-plugins-serving'] ?? null, 'the REST plugin serves its own route');

        // Each plugin keeps its own routes: the front plugin owns no REST namespace of the other.
        [$status] = $this->request('/?rest_route=' . rawurlencode('/' . FrontFixtureKernel::COMPONENT . '/v1/ping'));
        self::assertSame(404, $status);
    }

    /**
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function request(string $uri): array
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20, 'header' => 'Host: 127.0.0.1:' . self::$port]]);
        $body = (string) file_get_contents('http://127.0.0.1:' . self::$port . $uri, false, $context);
        $lines = \function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : $http_response_header;
        $headers = [];

        foreach (\array_slice($lines, 1) as $line) {
            [$name, $value] = array_map(trim(...), explode(':', $line, 2) + [1 => '']);
            $headers[strtolower($name)] = $value;
        }

        return [(int) (explode(' ', $lines[0] ?? '')[1] ?? 0), $headers, $body];
    }
}
