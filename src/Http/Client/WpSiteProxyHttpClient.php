<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Client;

use Middag\Framework\Http\Client\GuardedHttpClient;
use Symfony\Component\HttpClient\Exception\InvalidArgumentException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Keeps the proxy of a WordPress request to the site's own (WP-012, rules 19
 * and 20): the outermost layer of the client {@see WpHttpClientFactory}
 * builds, in front of the framework's {@see GuardedHttpClient}.
 *
 * The guarded client accepts the connected address of a request with a proxy
 * when it is the proxy's own, and does not pin the destination, because the
 * proxy resolves it. A `proxy` the caller chose would therefore let the
 * request connect to any address, loopback and cloud metadata included. The
 * proxy of a WordPress request is the one of `WP_PROXY_*`, set by the factory
 * from {@see WpHttpOptions}; a `proxy` or `no_proxy` option in a request or
 * in {@see self::withOptions()} is refused with an
 * {@see InvalidArgumentException} (a `TransportExceptionInterface`) before
 * any connection. So is `bindto`: a path there is a unix socket curl
 * connects to instead of the destination, which the guarded client would
 * only refuse once connected. So are the curl options of `extra.curl` that
 * Symfony accepts and that choose another address (`CURLOPT_CONNECT_TO`,
 * whose public target the guarded client would accept), another proxy or
 * socket, another resolver or resolver address, an Alt-Svc or HSTS cache
 * that may move the connection to another host and port, or another URL for
 * the proxy to fetch (`CURLOPT_REQUEST_TARGET`).
 *
 * @internal built by {@see WpHttpClientFactory}
 */
final class WpSiteProxyHttpClient implements HttpClientInterface
{
    /** The options that choose the proxy or the socket a request connects through. */
    private const array REFUSED_OPTIONS = ['proxy', 'no_proxy', 'bindto'];

    /**
     * The curl options Symfony accepts in `extra.curl` that send the
     * connection, or the resolution of a name, elsewhere than the pinned
     * address or the site's proxy (an Alt-Svc or HSTS cache may move it to
     * another host and port), or that ask the proxy for another URL than the
     * checked one (`CURLOPT_REQUEST_TARGET`). Keyed by curl's number, which
     * is what curl reads, so the refusal holds on a build that lacks the
     * constant. Symfony refuses the others itself.
     *
     * @var array<string, int>
     */
    private const array REFUSED_CURL_OPTIONS = [
        'CURLOPT_CONNECT_TO' => 10243,
        'CURLOPT_PRE_PROXY' => 10262,
        'CURLOPT_PROXYTYPE' => 101,
        'CURLOPT_PROXYPORT' => 59,
        'CURLOPT_ABSTRACT_UNIX_SOCKET' => 10264,
        'CURLOPT_DOH_URL' => 10279,
        'CURLOPT_DNS_SERVERS' => 10211,
        'CURLOPT_REQUEST_TARGET' => 10266,
        'CURLOPT_ALTSVC' => 10287,
        'CURLOPT_ALTSVC_CTRL' => 286,
        'CURLOPT_HSTS' => 10300,
        'CURLOPT_HSTS_CTRL' => 299,
        'CURLOPT_DNS_INTERFACE' => 10221,
        'CURLOPT_DNS_LOCAL_IP4' => 10222,
        'CURLOPT_DNS_LOCAL_IP6' => 10223,
    ];

    public function __construct(private HttpClientInterface $client) {}

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $this->refuseConnectionOptions($options);

        return $this->client->request($method, $url, $options);
    }

    public function stream(iterable|ResponseInterface $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->client->stream($responses, $timeout);
    }

    public function withOptions(array $options): static
    {
        $this->refuseConnectionOptions($options);

        $clone = clone $this;
        $clone->client = $this->client->withOptions($options);

        return $clone;
    }

    /**
     * @param array<array-key, mixed> $options
     */
    private function refuseConnectionOptions(array $options): void
    {
        foreach (self::REFUSED_OPTIONS as $name) {
            if (\array_key_exists($name, $options)) {
                throw $this->refusal($name);
            }
        }

        $curl = $options['extra']['curl'] ?? [];

        foreach (self::REFUSED_CURL_OPTIONS as $name => $number) {
            if (\is_array($curl) && \array_key_exists($number, $curl)) {
                throw $this->refusal($name);
            }
        }
    }

    private function refusal(string $name): InvalidArgumentException
    {
        return new InvalidArgumentException(\sprintf('The "%s" option is refused: a WordPress request connects only to its destination or to the proxy of WP_PROXY_HOST and WP_PROXY_PORT.', $name));
    }
}
