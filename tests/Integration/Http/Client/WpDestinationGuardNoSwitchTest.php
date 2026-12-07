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

use Middag\WordPress\Http\Client\WpDestinationGuard;
use Middag\WordPress\Http\Client\WpHttpClientFactory;
use Middag\WordPress\Http\Client\WpHttpOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;

/**
 * WP-012 rule 20 on a real WordPress: no option, constant or filter besides
 * WordPress's own `http_request_host_is_external` and `block_local_requests`
 * (and the `WP_HTTP_BLOCK_EXTERNAL`/`WP_ACCESSIBLE_HOSTS` pair, which only
 * add refusals) turns the guard off.
 *
 * @internal
 */
#[CoversClass(WpDestinationGuard::class)]
#[CoversClass(WpHttpClientFactory::class)]
final class WpDestinationGuardNoSwitchTest extends GuardOnWordPressTestCase
{
    #[Test]
    public function hasNoOffSwitch(): void
    {
        // The guard reads no constant, environment variable, option or
        // filter of its own: the one filter it applies is WordPress's.
        $source = (string) file_get_contents((string) (new ReflectionClass(WpDestinationGuard::class))->getFileName());
        $code = implode('', array_map(static fn (mixed $token): string => \is_array($token) ? (\in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token, token_get_all($source)));

        preg_match_all('/(?:apply_filters|applyFilters)\(\s*\'([^\']+)\'/i', $code, $filters);
        self::assertSame(['http_request_host_is_external'], array_values(array_unique($filters[1])));

        foreach (['defined(', 'constant(', 'getenv(', '$_ENV', '$_SERVER', 'get_option(', 'get_site_option(', 'has_filter(', 'did_action('] as $read) {
            self::assertStringNotContainsString($read, $code, 'The guard reads ' . $read);
        }

        // WordPress filters that look like switches do not open the guard,
        // nor do request options.
        foreach ([
            'pre_http_request' => static fn (): array => ['response' => ['code' => 200]],
            'http_request_args' => static fn (array $args): array => ['reject_unsafe_urls' => false] + $args,
            'http_request_reject_unsafe_urls' => static fn (): bool => false,
            'pre_http_send_through_proxy' => static fn (): bool => false,
            'block_local_requests' => static fn (): bool => false,
            'https_ssl_verify' => static fn (): bool => false,
        ] as $hook => $callback) {
            $this->filter($hook, $callback, 99);
        }

        $client = $this->client([self::HOME => ['127.0.0.1']]);
        $system = WpHttpClientFactory::create();

        foreach ([
            'name' => fn (): int => $client->request('GET', $this->url(self::HOME))->getStatusCode(),
            'literal' => static fn (): int => $system->request('GET', 'http://127.0.0.1:' . self::$port . '/')->getStatusCode(),
            'metadata' => static fn (): int => $system->request('GET', 'http://169.254.169.254/latest/meta-data/')->getStatusCode(),
            'resolve option' => fn (): int => $client->request('GET', $this->url(self::HOME), ['resolve' => [self::HOME => '93.184.215.14']])->getStatusCode(),
            'withOptions' => fn (): int => $client->withOptions(['resolve' => [self::HOME => '93.184.215.14'], 'verify_peer' => false])->request('GET', $this->url(self::HOME))->getStatusCode(),
            'built options' => fn (): int => WpHttpClientFactory::build(new WpHttpOptions(1.0, 0), new WpDestinationGuard(static fn (): array => ['127.0.0.1']))->request('GET', $this->url(self::HOME))->getStatusCode(),
        ] as $label => $request) {
            $this->assertRefused($request, $label);
        }

        // A no_proxy of the caller is refused before any connection, not by
        // the address check of the private destination.
        $this->assertRefused(fn (): int => $client->request('GET', $this->url(self::HOME), ['no_proxy' => '*', 'max_redirects' => 0])->getStatusCode(), 'no_proxy option', '"no_proxy" option is refused');

        self::assertSame([], $this->hits());
    }

    #[Test]
    public function aProxyOfTheCallerNeverOpensTheGuard(): void
    {
        // The destination is public by the seam; the "proxy" is the loopback
        // server. Only the WP_PROXY_* proxy of the site is ever used, so a
        // proxy of the request or of withOptions() is refused before any
        // connection, whatever no_proxy says.
        $client = $this->client([self::HOME => ['93.184.215.14']]);
        $proxy = 'http://127.0.0.1:' . self::$port;

        foreach ([
            'proxy and empty no_proxy' => fn (): int => $client->request('GET', $this->url(self::HOME, '/x'), ['proxy' => $proxy, 'no_proxy' => ''])->getStatusCode(),
            'proxy alone' => fn (): int => $client->request('GET', $this->url(self::HOME, '/x'), ['proxy' => $proxy])->getStatusCode(),
            'proxy by name' => fn (): int => $client->request('GET', $this->url(self::HOME, '/x'), ['proxy' => 'http://localhost:' . self::$port, 'no_proxy' => ''])->getStatusCode(),
            'metadata proxy' => fn (): int => $client->request('GET', $this->url(self::HOME, '/latest/meta-data/'), ['proxy' => 'http://169.254.169.254:80', 'no_proxy' => ''])->getStatusCode(),
            'withOptions proxy' => fn (): int => $client->withOptions(['proxy' => $proxy, 'no_proxy' => ''])->request('GET', $this->url(self::HOME, '/x'))->getStatusCode(),
        ] as $label => $request) {
            $this->assertRefused($request, $label, '"proxy" option is refused');
        }

        $this->assertRefused(fn (): int => $client->withOptions(['no_proxy' => ''])->request('GET', $this->url(self::HOME, '/x'))->getStatusCode(), 'withOptions no_proxy', '"no_proxy" option is refused');
        $this->assertRefused(fn (): int => $client->request('GET', $this->url(self::HOME, '/x'), ['extra' => ['curl' => [\CURLOPT_PROXY => $proxy]]])->getStatusCode(), 'curl proxy option', 'Cannot set "CURLOPT_PROXY"');

        // Symfony accepts these in extra.curl; a public CONNECT_TO target
        // would pass the check of the connected address, and a REQUEST_TARGET
        // asks a proxy for a URL never checked.
        $this->assertRefused(fn (): int => $client->request('GET', $this->url(self::HOME, '/x'), ['extra' => ['curl' => [\CURLOPT_CONNECT_TO => [self::HOME . ':' . self::$port . ':127.0.0.1:' . self::$port]]]])->getStatusCode(), 'curl connect_to option', '"CURLOPT_CONNECT_TO" option is refused');
        $this->assertRefused(fn (): int => $client->withOptions(['extra' => ['curl' => [\CURLOPT_PRE_PROXY => $proxy]]])->request('GET', $this->url(self::HOME, '/x'))->getStatusCode(), 'withOptions curl pre_proxy option', '"CURLOPT_PRE_PROXY" option is refused');
        $this->assertRefused(fn (): int => $client->request('GET', $this->url(self::HOME, '/x'), ['extra' => ['curl' => [\CURLOPT_REQUEST_TARGET => 'http://169.254.169.254/latest/meta-data/']]])->getStatusCode(), 'curl request_target option', '"CURLOPT_REQUEST_TARGET" option is refused');

        self::assertSame([], $this->hits());
    }

    #[Test]
    public function aBindtoOfTheCallerIsRefusedBeforeAnyConnection(): void
    {
        // A bindto that names a file is a unix socket curl connects to
        // instead of the destination. The listener here would get that
        // connection; the option is refused before it, in a request and in
        // withOptions().
        $path = '/tmp/middag-wp-bindto-' . getmypid() . '.sock';
        @unlink($path);
        $listener = stream_socket_server('unix://' . $path, $errno, $error);
        self::assertIsResource($listener, $error);

        try {
            $client = $this->client([self::HOME => ['93.184.215.14']], timeout: 1.0);

            $this->assertRefused(fn (): int => $client->request('GET', $this->url(self::HOME, '/x'), ['bindto' => $path])->getStatusCode(), 'bindto option', '"bindto" option is refused');
            $this->assertRefused(fn (): int => $client->withOptions(['bindto' => $path])->request('GET', $this->url(self::HOME, '/x'))->getStatusCode(), 'withOptions bindto', '"bindto" option is refused');

            stream_set_blocking($listener, false);
            self::assertFalse(@stream_socket_accept($listener, 0), 'The unix socket got a connection.');
        } finally {
            fclose($listener);
            @unlink($path);
        }
    }
}
