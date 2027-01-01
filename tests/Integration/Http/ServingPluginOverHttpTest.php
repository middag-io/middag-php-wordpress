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
use Middag\WordPress\Tests\Integration\Http\Fixture\RestTwinKernel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * WP-011 "Serving plugin" over real HTTP (`php -S` serving the WordPress of
 * the suite through `serve_request()`, so `wp_is_serving_rest_request()` is
 * the real one): the outermost REST route of the plugin serves the request,
 * even after a `rest_do_request()` made on `rest_api_init`, and the plugin's
 * route reached by a nested `rest_do_request()` from a route outside the
 * plugin is a sub-request that never takes the serving plugin.
 *
 * @internal
 */
final class ServingPluginOverHttpTest extends TestCase
{
    private const string NS = '/' . RestFixtureKernel::COMPONENT . '/v1';

    /** @var null|resource */
    private static $server;

    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        self::$port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/Fixture/rest-server.php'],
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
        parent::tearDownAfterClass();
    }

    #[Test]
    public function theOutermostRouteOfThePluginServesTheRequest(): void
    {
        [$status, $headers, $body] = $this->request('GET', self::NS . '/ping', ['X-Rest-Fixture-Serving: 1']);

        self::assertSame(200, $status, $body);
        self::assertSame(RestFixtureKernel::COMPONENT, $headers['x-rest-fixture-serving'] ?? null);
    }

    #[Test]
    public function theAnswerSaysTheIdOfTheRequestAndNeverTheOneThatCameWithIt(): void
    {
        [$status, $first, $body] = $this->request('GET', self::NS . '/ping', ['X-Request-Id: from-outside']);
        [, $second] = $this->request('GET', self::NS . '/ping', []);

        self::assertSame(200, $status, $body);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first['x-request-id'] ?? '');
        self::assertNotSame($first['x-request-id'] ?? null, $second['x-request-id'] ?? null);
    }

    #[Test]
    public function aDispatchBeforeTheServedOneDoesNotTakeItsPlace(): void
    {
        // rest_do_request() on rest_api_init reaches rest_pre_dispatch first.
        [$status, $headers, $body] = $this->request('GET', self::NS . '/ping', ['X-Rest-Fixture-Serving: 1', 'X-Rest-Fixture-Early-Dispatch: 1']);

        self::assertSame(200, $status, $body);
        self::assertSame(RestFixtureKernel::COMPONENT, $headers['x-rest-fixture-serving'] ?? null, 'the served route of the plugin is still the main request');
    }

    #[Test]
    public function aPluginNestedInAnotherPluginsRouteArmsNoTerminate(): void
    {
        // Two REST plugins on one site: the twin's route serves the request
        // and dispatches this plugin's route inside it.
        [$status, , $body] = $this->request('GET', '/' . RestTwinKernel::COMPONENT . '/v1/nest', ['X-Rest-Fixture-Twin: 1']);

        self::assertSame(200, $status, $body);
        self::assertSame(['inner_status' => 200, 'serving' => RestTwinKernel::COMPONENT, 'armed_by_inner' => 0], json_decode($body, true), 'the nested plugin answered as a sub-request and armed no terminate on shutdown');
    }

    #[Test]
    public function aNestedRestDoRequestIsASubRequestThatNeverServes(): void
    {
        [$status, $headers, $body] = $this->request('GET', '/serving-fixture/v1/nested', ['X-Rest-Fixture-Serving: 1']);

        self::assertSame(200, $status, $body);
        self::assertSame(['inner_status' => 200, 'serving_after_inner' => null], json_decode($body, true), 'the plugin answered the nested read without serving the request');
        self::assertSame('none', $headers['x-rest-fixture-serving'] ?? null);
    }

    /**
     * @param list<string> $headers
     *
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function request(string $method, string $route, array $headers, string $query = ''): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", ['Host: localhost', ...$headers]),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 20,
        ]]);

        $body = file_get_contents('http://127.0.0.1:' . self::$port . '/?rest_route=' . rawurlencode($route) . $query, false, $context);
        $lines = \function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : $http_response_header;
        self::assertNotSame([], $lines, 'No response from the php -S server.');

        $status = (int) (explode(' ', $lines[0])[1] ?? 0);
        $parsed = [];

        foreach (\array_slice($lines, 1) as $line) {
            [$name, $value] = array_map(trim(...), explode(':', $line, 2) + [1 => '']);
            $parsed[strtolower($name)] = $value;
        }

        return [$status, $parsed, \is_string($body) ? $body : ''];
    }
}
