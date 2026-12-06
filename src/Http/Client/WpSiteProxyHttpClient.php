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
 * only refuse once connected.
 *
 * @internal built by {@see WpHttpClientFactory}
 */
final class WpSiteProxyHttpClient implements HttpClientInterface
{
    /** The options that choose the proxy or the socket a request connects through. */
    private const array REFUSED_OPTIONS = ['proxy', 'no_proxy', 'bindto'];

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
                throw new InvalidArgumentException(\sprintf('The "%s" option is refused: a WordPress request connects only to its destination or to the proxy of WP_PROXY_HOST and WP_PROXY_PORT.', $name));
            }
        }
    }
}
