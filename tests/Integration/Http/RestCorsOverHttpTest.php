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

use Middag\WordPress\Tests\Integration\Fixtures\RecordingErrorReporter;
use Middag\WordPress\Tests\Integration\Http\Fixture\RestFixtureKernel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WP_User;

/**
 * WP-008, rule 17, over real HTTP: the suite's WordPress served by `php -S`
 * with the fixture plugin booted, so a response carries the headers PHP
 * really sends after WordPress core's `rest_send_cors_headers()`. A route of
 * the kernel carries only the CORS headers of its `#[Cors]`, and the index of
 * a namespace of the kernel none; a route of WordPress keeps WordPress's.
 *
 * @internal
 */
final class RestCorsOverHttpTest extends TestCase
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
    public function aRouteWithoutCorsSendsNoCorsHeaderToAForeignOrigin(): void
    {
        [$status, $headers] = $this->request('GET', self::NS . '/ping', ['Origin: https://evil.example']);

        self::assertSame(200, $status);
        self::assertSame([], $this->cors($headers));
    }

    /**
     * A page of another site loads this address with `<script>`: no CORS header
     * is asked for.
     */
    #[Test]
    public function noRouteOfThePluginAnswersInsideAFunctionOfTheCaller(): void
    {
        [$status, , $plain] = $this->request('GET', self::NS . '/ping', []);
        self::assertSame(200, $status);

        foreach (['/ping', '/cors', ''] as $path) {
            [$status, , $body] = $this->request('GET', self::NS . $path, [], '&_jsonp=steal');

            self::assertSame(400, $status, $path);
            self::assertStringContainsString('"http_error"', $body);
            self::assertStringNotContainsString(trim($plain, '{}'), $body);
        }

        [$status, , $body] = $this->request('GET', '/wp/v2/types', [], '&_jsonp=theirs');
        self::assertSame(200, $status, 'the routes of WordPress and of the other plugins are left as they are');
        self::assertStringContainsString('theirs(', $body);
    }

    /**
     * The person says this number, and it is in the log: it is in the answer of
     * every error of the plugin, whoever wrote it.
     */
    #[Test]
    #[TestWith(['/explode', 500, 'the action'])]
    #[TestWith(['/items/1', 401, 'the gate'])]
    #[TestWith(['/nowhere', 404, 'WordPress, for a route that does not exist'])]
    public function everyErrorSaysTheIdOfTheRequestInTheHeaderAndInTheBody(string $path, int $expected, string $who): void
    {
        [$status, $headers, $body] = $this->request('GET', self::NS . $path, []);
        $answer = json_decode($body, true);

        self::assertSame($expected, $status, $who);
        self::assertIsArray($answer);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $headers['x-request-id'] ?? '', $who);
        self::assertSame($headers['x-request-id'], $answer['request'] ?? $answer['data']['request'] ?? null, $who);

        [, $theirs, $body] = $this->request('GET', '/wp/v2/nowhere', []);
        self::assertArrayNotHasKey('x-request-id', $theirs, 'an error of another plugin is left as it is');
        self::assertStringNotContainsString('"request"', $body);
    }

    #[Test]
    public function onlyAnUnexpectedErrorIsReportedAndOnce(): void
    {
        RecordingErrorReporter::take();
        [$refused] = $this->request('GET', self::NS . '/items/1', []);
        self::assertSame(401, $refused);
        self::assertSame([], RecordingErrorReporter::take());

        [$status, $headers] = $this->request('GET', self::NS . '/explode', []);
        self::assertSame(500, $status);
        $reports = RecordingErrorReporter::take();

        self::assertCount(1, $reports);
        self::assertSame([RuntimeException::class, 'The item store is down.'], \array_slice($reports[0], 0, 2));
        self::assertSame('server_error', $reports[0][2]['code']);
        self::assertSame($headers['x-request-id'], $reports[0][2]['requestId']);
    }

    #[Test]
    public function thePreflightOfAProtectedRouteGetsNoCorsHeader(): void
    {
        [$status, $headers, $body] = $this->request('OPTIONS', self::NS . '/items/1', ['Origin: https://evil.example', 'Access-Control-Request-Method: DELETE']);

        self::assertSame(204, $status);
        self::assertSame([], $this->cors($headers));
        self::assertStringNotContainsString('DELETE', $body);
    }

    #[Test]
    public function aCorsRouteAnswersOnlyItsOriginsWithItsCredentialsFlag(): void
    {
        [, $evil] = $this->request('GET', self::NS . '/cors', ['Origin: https://evil.example']);
        self::assertSame([], $this->cors($evil));

        [$status, $good] = $this->request('GET', self::NS . '/cors', ['Origin: https://good.example']);
        self::assertSame(200, $status);
        self::assertSame(['access-control-allow-origin' => 'https://good.example'], $this->cors($good));

        [$status, $preflight] = $this->request('OPTIONS', self::NS . '/cors', ['Origin: https://good.example', 'Access-Control-Request-Method: GET']);
        self::assertSame(204, $status);
        self::assertSame([
            'access-control-allow-origin' => 'https://good.example',
            'access-control-allow-methods' => 'GET',
            'access-control-allow-headers' => 'X-WP-Nonce',
        ], $this->cors($preflight));

        [, $evilPreflight] = $this->request('OPTIONS', self::NS . '/cors', ['Origin: https://evil.example', 'Access-Control-Request-Method: GET']);
        self::assertSame([], $this->cors($evilPreflight));
    }

    #[Test]
    public function aRefusalOfTheGateCarriesThePolicyOfTheRoute(): void
    {
        [$status, $headers] = $this->request('GET', self::NS . '/cors/items', ['Origin: https://good.example']);

        self::assertSame(401, $status);
        self::assertSame(['access-control-allow-origin' => 'https://good.example', 'access-control-allow-credentials' => 'true'], $this->cors($headers));
    }

    #[Test]
    public function anEnvelopedResponseCarriesOnlyThePolicyOfTheRoute(): void
    {
        foreach (['/ping', '/items/1', '/cors', '/cors/items'] as $path) {
            [$status, $headers] = $this->request('GET', self::NS . $path, ['Origin: https://evil.example'], '&_envelope=1');

            self::assertSame(200, $status, $path);
            self::assertSame([], $this->cors($headers), $path);
        }

        [, $good] = $this->request('GET', self::NS . '/cors', ['Origin: https://good.example'], '&_envelope=1');
        self::assertSame(['access-control-allow-origin' => 'https://good.example'], $this->cors($good));

        [, $refused] = $this->request('GET', self::NS . '/cors/items', ['Origin: https://good.example'], '&_envelope=1');
        self::assertSame(['access-control-allow-origin' => 'https://good.example', 'access-control-allow-credentials' => 'true'], $this->cors($refused));

        [, $preflight] = $this->request('OPTIONS', self::NS . '/cors', ['Origin: https://good.example', 'Access-Control-Request-Method: GET'], '&_envelope=1');
        self::assertSame([
            'access-control-allow-origin' => 'https://good.example',
            'access-control-allow-methods' => 'GET',
            'access-control-allow-headers' => 'X-WP-Nonce',
        ], $this->cors($preflight));
    }

    #[Test]
    public function aKernelPathNoEndpointAnsweredGetsNoCorsHeader(): void
    {
        [$status, $headers] = $this->request('GET', self::NS . '/items/abc', ['Origin: https://evil.example']);

        self::assertSame(404, $status);
        self::assertSame([], $this->cors($headers));

        // WordPress refuses a cookie with a forged nonce before any dispatch.
        $admin = get_user_by('login', 'admin');
        self::assertInstanceOf(WP_User::class, $admin);
        $cookie = LOGGED_IN_COOKIE . '=' . rawurlencode(wp_generate_auth_cookie($admin->ID, time() + 3600, 'logged_in'));

        [$status, $headers, $body] = $this->request('GET', self::NS . '/cors', ['Origin: https://evil.example', 'Cookie: ' . $cookie, 'X-WP-Nonce: forged']);

        self::assertSame(403, $status);
        self::assertStringContainsString('rest_cookie_invalid_nonce', $body);
        self::assertSame([], $this->cors($headers));
    }

    #[Test]
    public function theIndexOfANamespaceOfTheKernelGetsNoCorsHeader(): void
    {
        [$status, $headers, $body] = $this->request('GET', self::NS, ['Origin: https://evil.example']);

        self::assertSame(200, $status);
        self::assertSame(ltrim(self::NS, '/'), json_decode($body, true)['namespace'] ?? null);
        self::assertSame([], $this->cors($headers));

        [, $enveloped] = $this->request('GET', self::NS, ['Origin: https://evil.example'], '&_envelope=1');
        self::assertSame([], $this->cors($enveloped));

        [, $options] = $this->request('OPTIONS', self::NS, ['Origin: https://evil.example', 'Access-Control-Request-Method: GET']);
        self::assertSame([], $this->cors($options));
    }

    #[Test]
    public function aRouteOfWordPressKeepsTheHeadersOfWordPress(): void
    {
        [$status, $headers] = $this->request('GET', '/', ['Origin: https://evil.example']);

        self::assertSame(200, $status);
        self::assertSame('https://evil.example', $this->cors($headers)['access-control-allow-origin'] ?? null);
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

    /**
     * @param array<string, string> $headers
     *
     * @return array<string, string>
     */
    private function cors(array $headers): array
    {
        return array_filter($headers, static fn (string $name): bool => str_starts_with($name, 'access-control-'), ARRAY_FILTER_USE_KEY);
    }
}
