<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Client;

use Closure;
use Middag\WordPress\Http\Client\WpDestinationGuard;
use Middag\WordPress\Http\Client\WpHttpClientFactory;
use Middag\WordPress\Http\Client\WpHttpOptions;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/**
 * The WordPress HTTP client on a real WordPress, with real curl, against
 * two targets on one port: `127.0.0.1` (tag `v4`) and `[::1]` (tag `v6`), each a
 * `php -S` behind `Fixture/tls-relay.php`, which record every request they get. No WordPress function is
 * stubbed: `wp_http_validate_url()`, `WP_Http::block_request()` and the
 * filters are WordPress's own.
 *
 * The site's `home` and `siteurl` are `http://site.test` while a test runs,
 * a name the system cannot resolve: WordPress skips its own address check
 * for the home host and `WP_HTTP_BLOCK_EXTERNAL` (on in the suite's
 * `wp-config.php`) lets requests to the site through, so a test reaches the
 * guard's address check through that host with the answers its DNS seam
 * scripts, and a request that curl resolved by itself would fail.
 *
 * @internal
 */
abstract class GuardOnWordPressTestCase extends TestCase
{
    protected const string HOME = 'site.test';

    protected static int $port = 0;

    private static string $log = '';

    /** @var list<resource> */
    private static array $servers = [];

    /** @var list<array{string, Closure, int, int}> */
    private array $filters = [];

    private bool $siteHostAllowance = false;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$log = (string) tempnam(sys_get_temp_dir(), 'wp-http-hits-');
        self::$port = self::freePort();

        foreach (['v4' => '127.0.0.1', 'v6' => '[::1]'] as $tag => $address) {
            $plain = self::freePort();

            foreach ([
                [$plain, '127.0.0.1', [PHP_BINARY, '-S', '127.0.0.1:' . $plain, __DIR__ . '/Fixture/target-server.php']],
                [self::$port, trim($address, '[]'), [PHP_BINARY, __DIR__ . '/Fixture/tls-relay.php', $address, (string) self::$port, (string) $plain, TestCertificate::file(), self::$log, $tag]],
            ] as [$port, $host, $command]) {
                $server = proc_open(
                    $command,
                    [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                    $pipes,
                    null,
                    ['MIDDAG_HIT_LOG' => self::$log, 'MIDDAG_HIT_TAG' => $tag] + getenv(),
                );

                if (!\is_resource($server)) {
                    throw new RuntimeException('The target ' . $tag . ' did not start.');
                }

                self::$servers[] = $server;
                self::waitFor($host, $port);
            }
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$servers as $server) {
            proc_terminate($server);
            proc_close($server);
        }

        self::$servers = [];
        @unlink(self::$log);

        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        file_put_contents(self::$log, '');
        $port = self::$port;
        $this->filter('pre_option_home', static fn (): string => 'http://' . self::HOME);
        $this->filter('pre_option_siteurl', static fn (): string => 'http://' . self::HOME);
        $this->filter('http_allowed_safe_ports', static fn (array $ports): array => [...$ports, $port]);

        // WordPress core allows the site's own host and the
        // allowed_redirect_hosts through http_request_host_is_external
        // (allowed_http_request_hosts, default-filters.php). A test takes
        // that allowance off, so the home host is judged like any host;
        // WpDestinationGuardSiteHostTest proves the allowance itself.
        $this->siteHostAllowance = remove_filter('http_request_host_is_external', 'allowed_http_request_hosts', 10);
    }

    protected function tearDown(): void
    {
        foreach ($this->filters as [$hook, $callback, $priority]) {
            remove_filter($hook, $callback, $priority);
        }

        $this->filters = [];

        if ($this->siteHostAllowance) {
            add_filter('http_request_host_is_external', 'allowed_http_request_hosts', 10, 2);
        }
    }

    /**
     * Put back WordPress core's allowance of the site's own host.
     */
    protected function restoreTheSiteHostAllowance(): void
    {
        if ($this->siteHostAllowance) {
            add_filter('http_request_host_is_external', 'allowed_http_request_hosts', 10, 2);
            $this->siteHostAllowance = false;
        }
    }

    /**
     * Add a filter for this test only.
     */
    protected function filter(string $hook, Closure $callback, int $priority = 10, int $arguments = 1): void
    {
        add_filter($hook, $callback, $priority, $arguments);
        $this->filters[] = [$hook, $callback, $priority, $arguments];
    }

    /**
     * Let `http_request_host_is_external` allow these hosts, as a site does
     * for an internal service.
     *
     * @param list<string> $hosts
     */
    protected function allow(array $hosts): void
    {
        $this->filter('http_request_host_is_external', static fn (mixed $external, string $host): mixed => \in_array($host, $hosts, true) ? true : $external, 10, 2);
    }

    /**
     * The WordPress client with the guard's DNS seam scripted: each host
     * answers its list one entry per call, the last one repeated; a host the
     * table does not name has no address. Null keeps the system resolver.
     *
     * @param null|array<string, list<list<string>|string>> $dns
     * @param array<string, int>                            $calls the number of answers given, per host
     */
    protected function client(?array $dns = null, array &$calls = [], float $timeout = 3.0): HttpClientInterface
    {
        $resolve = null;

        if ($dns !== null) {
            $resolve = static function (string $host) use ($dns, &$calls): array {
                $answers = $dns[$host] ?? [];
                $index = $calls[$host] = ($calls[$host] ?? 0) + 1;

                return $answers === [] ? [] : (array) $answers[min($index, \count($answers)) - 1];
            };
        }

        // Only while the client reads the options of the site.
        $trust = static fn (): string => TestCertificate::file();
        add_filter('https_ssl_verify', $trust);

        try {
            return WpHttpClientFactory::build(new WpHttpOptions($timeout), new WpDestinationGuard($resolve));
        } finally {
            remove_filter('https_ssl_verify', $trust);
        }
    }

    protected function url(string $host, string $path = '/'): string
    {
        return 'https://' . $host . ':' . self::$port . $path;
    }

    /**
     * @return list<array{tag: string, target: string, host: string, authorization: bool}>
     */
    protected function hits(): array
    {
        $hits = [];

        foreach (file(self::$log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $hits[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        }

        return $hits;
    }

    /**
     * The tags and targets of the requests the servers got, in order.
     *
     * @return list<string>
     */
    protected function reached(): array
    {
        return array_map(static fn (array $hit): string => $hit['tag'] . ' ' . $hit['target'], $this->hits());
    }

    /**
     * The request throws a TransportExceptionInterface, with this message
     * when one is given, and no server gets a request from it.
     */
    protected function assertRefused(Closure $request, string $label, ?string $message = null): void
    {
        $before = \count($this->hits());

        try {
            $request();
        } catch (TransportExceptionInterface $exception) {
            if ($message !== null) {
                self::assertStringContainsString($message, $exception->getMessage(), $label . ': refused for another reason.');
            }

            self::assertCount($before, $this->hits(), $label . ': a server got the request.');

            return;
        } catch (Throwable $other) {
            self::fail($label . ': refused with ' . $other::class . ' (' . $other->getMessage() . '), not a TransportExceptionInterface.');
        }

        self::fail($label . ': the request was not refused.');
    }

    /**
     * Run the client in a process of its own, where the constants of the
     * configuration are defined before WordPress loads.
     *
     * @param array<string, mixed>  $config see Fixture/client-probe.php
     * @param array<string, string> $env    variables added to the environment of the process
     *
     * @return array<string, mixed>
     */
    protected function probe(array $config, array $env = []): array
    {
        $config += ['ports' => [self::$port], 'filters' => ['https_ssl_verify' => TestCertificate::file()]];
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/Fixture/client-probe.php', json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env === [] ? null : $env + getenv(),
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $result = json_decode(trim((string) strrchr("\n" . $output, "\n")), true);
        self::assertIsArray($result, 'The probe printed no result: ' . $output . $errors);

        return $result;
    }

    private static function freePort(): int
    {
        for ($attempt = 0; $attempt < 20; ++$attempt) {
            $socket = stream_socket_server('tcp://127.0.0.1:0');

            if ($socket === false) {
                continue;
            }

            $name = (string) stream_socket_get_name($socket, false);
            $port = (int) substr($name, (int) strrpos($name, ':') + 1);
            $v6 = @stream_socket_server('tcp://[::1]:' . $port);
            fclose($socket);

            if ($v6 !== false) {
                fclose($v6);

                return $port;
            }
        }

        throw new RuntimeException('No port is free on both 127.0.0.1 and [::1]; the IPv6 loopback is required by these tests.');
    }

    private static function waitFor(string $address, int $port): void
    {
        for ($i = 0; $i < 100; ++$i) {
            $probe = @stream_socket_client('tcp://' . (str_contains($address, ':') ? '[' . $address . ']' : $address) . ':' . $port, $errno, $error, 0.1);

            if (\is_resource($probe)) {
                fclose($probe);

                return;
            }

            usleep(50_000);
        }

        throw new RuntimeException('The target on ' . $address . ' did not start.');
    }
}
