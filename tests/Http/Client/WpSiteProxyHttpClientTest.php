<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Client;

use Closure;
use Middag\WordPress\Http\Client\WpSiteProxyHttpClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * WP-012 rules 19 and 20: the options that choose where a request connects
 * (`proxy`, `no_proxy`, `bindto` and the curl options of {@see
 * WpSiteProxyHttpClient} in `extra.curl`) are refused, in a request and in
 * withOptions(), before the inner client is asked.
 *
 * @internal
 */
#[CoversClass(WpSiteProxyHttpClient::class)]
final class WpSiteProxyHttpClientTest extends TestCase
{
    #[Test]
    #[DataProvider('connectionOptions')]
    public function refusesTheOptionInARequest(string $name, array $options): void
    {
        $calls = 0;
        $client = $this->client($calls);

        $this->assertRefusal(static fn (): mixed => $client->request('GET', 'https://example.com/', $options), $name);
        self::assertSame(0, $calls, 'The inner client was asked.');
    }

    #[Test]
    #[DataProvider('connectionOptions')]
    public function refusesTheOptionInWithOptions(string $name, array $options): void
    {
        $calls = 0;
        $client = $this->client($calls);

        $this->assertRefusal(static fn (): mixed => $client->withOptions($options), $name);
        self::assertSame(0, $calls, 'The inner client was asked.');
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function connectionOptions(): iterable
    {
        yield 'proxy' => ['proxy', ['proxy' => 'http://127.0.0.1:3128']];

        yield 'empty no_proxy' => ['no_proxy', ['no_proxy' => '']];

        yield 'no_proxy wildcard' => ['no_proxy', ['no_proxy' => '*']];

        yield 'null proxy' => ['proxy', ['proxy' => null]];

        yield 'bindto socket' => ['bindto', ['bindto' => '/var/run/docker.sock']];

        yield 'bindto interface' => ['bindto', ['bindto' => '127.0.0.1:0']];

        // Curl options Symfony accepts in extra.curl that send the
        // connection, or the name resolution, elsewhere. Keyed by number, as
        // curl reads them, so a build that lacks the constant is covered too.
        foreach ([
            'CURLOPT_CONNECT_TO' => [10243, ['example.com:443:93.184.215.14:443']],
            'CURLOPT_PRE_PROXY' => [10262, 'socks5h://127.0.0.1:1080'],
            'CURLOPT_PROXYTYPE' => [101, 4],
            'CURLOPT_PROXYPORT' => [59, 22],
            'CURLOPT_ABSTRACT_UNIX_SOCKET' => [10264, 'docker'],
            'CURLOPT_DOH_URL' => [10279, 'https://127.0.0.1/dns-query'],
            'CURLOPT_DNS_SERVERS' => [10211, '127.0.0.1'],
            'CURLOPT_REQUEST_TARGET' => [10266, 'http://169.254.169.254/latest/meta-data/'],
            // An Alt-Svc answer of the origin may move the connection to another host and port.
            'CURLOPT_ALTSVC' => [10287, '/tmp/altsvc.txt'],
            'CURLOPT_ALTSVC_CTRL' => [286, 1 << 3],
            'CURLOPT_HSTS' => [10300, '/tmp/hsts.txt'],
            'CURLOPT_HSTS_CTRL' => [299, 1],
            // The interface and source addresses the proxy name is resolved from.
            'CURLOPT_DNS_INTERFACE' => [10221, 'lo'],
            'CURLOPT_DNS_LOCAL_IP4' => [10222, '127.0.0.1'],
            'CURLOPT_DNS_LOCAL_IP6' => [10223, '::1'],
        ] as $name => [$number, $value]) {
            if (\defined($name)) {
                self::assertSame($number, \constant($name), $name);
            }

            yield 'extra.curl ' . $name => [$name, ['extra' => ['curl' => [$number => $value]]]];
        }
    }

    #[Test]
    public function forwardsAnyOtherOption(): void
    {
        $calls = 0;
        $client = $this->client($calls)->withOptions(['timeout' => 2.0, 'extra' => ['curl' => [\CURLOPT_TCP_KEEPALIVE => 1]]]);

        self::assertSame(200, $client->request('GET', 'https://example.com/', ['headers' => ['X-Test' => '1'], 'max_redirects' => 0, 'extra' => ['curl' => [\CURLOPT_TCP_KEEPALIVE => 1]]])->getStatusCode());
        self::assertSame(1, $calls);
    }

    private function client(int &$calls): WpSiteProxyHttpClient
    {
        return new WpSiteProxyHttpClient(new MockHttpClient(static function () use (&$calls): MockResponse {
            ++$calls;

            return new MockResponse('ok');
        }));
    }

    private function assertRefusal(Closure $call, string $name): void
    {
        try {
            $call();
        } catch (TransportExceptionInterface $transportException) {
            self::assertStringContainsString('"' . $name . '" option is refused', $transportException->getMessage());

            return;
        }

        self::fail('The "' . $name . '" option was not refused.');
    }
}
