<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http;

use Middag\WordPress\Http\WpResponseEmitter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Over a real web SAPI (`php -S`), the status the emitter sends survives the
 * headers PHP treats as status hints: a `Location` with a status other than
 * 201 or 3xx (PHP would send 302) and a `WWW-Authenticate` (PHP would send
 * 401), because every header line carries the response's status, as
 * Symfony's `sendHeaders()` does.
 *
 * @internal
 */
#[CoversClass(WpResponseEmitter::class)]
final class WpResponseEmitterOverHttpTest extends TestCase
{
    /** @var null|resource */
    private static $process;

    private static string $directory = '';

    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        self::$directory = sys_get_temp_dir() . '/mdg-emitter-http-' . bin2hex(random_bytes(4));
        mkdir(self::$directory, 0o777, true);
        $autoload = var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $host = var_export(__DIR__ . '/../Conformance/Fixture/emitter-host.php', true);
        file_put_contents(self::$directory . '/router.php', <<<PHP
            <?php
            declare(strict_types=1);
            require {$autoload};
            require {$host};

            use Symfony\\Component\\HttpFoundation\\Response;

            \$response = match (trim((string) parse_url((string) \$_SERVER['REQUEST_URI'], PHP_URL_PATH), '/')) {
                'accepted-with-location' => new Response('queued', 202, ['Location' => '/jobs/7']),
                'ok-with-location' => new Response('here', 200, ['Location' => '/elsewhere']),
                'forbidden-with-challenge' => new Response('no', 403, ['WWW-Authenticate' => 'Bearer realm="acme"']),
                'created-with-location' => new Response('made', 201, ['Location' => '/items/1']),
                default => (new Response('custom', 299))->setStatusCode(299, 'Acme Custom'),
            };
            (new \\Middag\\WordPress\\Http\\WpResponseEmitter(new \\Psr\\Log\\NullLogger()))->emit(\$response);
            PHP);

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        self::$port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $process = proc_open(
            [\PHP_BINARY, '-d', 'display_errors=1', '-d', 'xdebug.mode=off', '-S', '127.0.0.1:' . self::$port, self::$directory . '/router.php'],
            [1 => ['file', self::$directory . '/server.log', 'a'], 2 => ['file', self::$directory . '/server.log', 'a']],
            $pipes,
        );
        self::assertIsResource($process);
        self::$process = $process;

        for ($i = 0; $i < 100; ++$i) {
            $probe = @fsockopen('127.0.0.1', self::$port, $errno, $errstr, 0.1);

            if ($probe !== false) {
                fclose($probe);

                return;
            }

            usleep(50_000);
        }

        self::fail('php -S did not start.');
    }

    public static function tearDownAfterClass(): void
    {
        if (\is_resource(self::$process)) {
            proc_terminate(self::$process, 9);
            proc_close(self::$process);
        }

        foreach (glob(self::$directory . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir(self::$directory);
    }

    #[Test]
    #[DataProvider('statusHints')]
    public function theResponseStatusSurvivesAStatusHintHeader(string $path, int $status, string $header): void
    {
        [$line, $headers] = $this->get($path);

        self::assertSame($status, (int) (explode(' ', $line)[1] ?? 0), $line);
        self::assertArrayHasKey(strtolower($header), $headers);
    }

    /**
     * @return iterable<string, array{0: string, 1: int, 2: string}>
     */
    public static function statusHints(): iterable
    {
        yield 'a 202 with Location stays 202' => ['accepted-with-location', 202, 'Location'];

        yield 'a 200 with Location stays 200' => ['ok-with-location', 200, 'Location'];

        yield 'a 403 with WWW-Authenticate stays 403' => ['forbidden-with-challenge', 403, 'WWW-Authenticate'];

        yield 'a 201 with Location stays 201' => ['created-with-location', 201, 'Location'];
    }

    #[Test]
    public function theProtocolIsTheOneWordPressReads(): void
    {
        // wp_get_server_protocol() of the host reads SERVER_PROTOCOL.
        [$old] = $this->get('created-with-location', '1.0');
        [$new] = $this->get('created-with-location', '1.1');

        self::assertStringStartsWith('HTTP/1.0 201', $old);
        self::assertStringStartsWith('HTTP/1.1 201', $new);
    }

    #[Test]
    public function theStatusLineCarriesTheResponseText(): void
    {
        [$line] = $this->get('custom');

        self::assertStringEndsWith('299 Acme Custom', $line);
    }

    /**
     * @return array{0: string, 1: array<string, string>}
     */
    private function get(string $path, string $protocol = '1.1'): array
    {
        $stream = @fopen('http://127.0.0.1:' . self::$port . '/' . $path, 'r', false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10, 'follow_location' => 0, 'protocol_version' => (float) $protocol]]));
        self::assertIsResource($stream, (string) @file_get_contents(self::$directory . '/server.log'));

        /** @var list<string> $lines */
        $lines = stream_get_meta_data($stream)['wrapper_data'] ?? [];
        fclose($stream);
        $headers = [];

        foreach (\array_slice($lines, 1) as $header) {
            [$name, $value] = array_map(trim(...), explode(':', $header, 2) + [1 => '']);
            $headers[strtolower($name)] = $value;
        }

        return [(string) ($lines[0] ?? ''), $headers];
    }
}
