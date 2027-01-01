<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Client;

use Middag\Framework\Http\Client\GuardedHttpClient;
use Middag\Framework\Http\Client\RequestIdHttpClient;
use Middag\Framework\Observability\RequestId;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Builds the WordPress HTTP client at run time (WP-012, rule 14): Symfony's
 * client with the {@see WpHttpOptions} of the site, behind the framework's
 * {@see GuardedHttpClient} with the {@see WpDestinationGuard}.
 *
 * `WpBootstrap::configure()` binds `HttpClientInterface` with this factory,
 * so the container dump holds the call and never the options: the proxy
 * password and the `https_ssl_verify` answer are read when the client is
 * first built in a request.
 *
 * The guard is given the options it applies itself: the proxy (or that
 * there is none), whose host is the only one its `resolveProxy()` accepts,
 * and `no_proxy`, so it tells the proxy's address from a
 * destination's, and `max_redirects`, which its own redirect loop follows
 * (the transport gets 0).
 *
 * In front of it, {@see WpSiteProxyHttpClient} refuses a `proxy`,
 * `no_proxy` or `bindto` of the caller, so the proxy is only ever the
 * site's and no unix socket replaces the destination.
 *
 * @internal
 */
final class WpHttpClientFactory
{
    /**
     * Each call carries the id of the request (`X-Request-Id`), unless the
     * caller sends its own.
     */
    public static function create(RequestId $requestId): HttpClientInterface
    {
        return new RequestIdHttpClient(self::build(new WpHttpOptions(), new WpDestinationGuard()), $requestId);
    }

    /**
     * The same stack over the given options and guard: a test passes a guard
     * with a scripted DNS seam.
     *
     * @internal tests only
     */
    public static function build(WpHttpOptions $settings, WpDestinationGuard $guard): HttpClientInterface
    {
        $options = $settings->toArray();
        $guardOptions = array_intersect_key($options, ['proxy' => true, 'no_proxy' => true, 'max_redirects' => true]);
        $guard = $guard->withProxy(isset($options['proxy']) && \is_string($options['proxy']) ? $options['proxy'] : null);

        return new WpSiteProxyHttpClient((new GuardedHttpClient(HttpClient::create($options), $guard))->withOptions($guardOptions));
    }
}
