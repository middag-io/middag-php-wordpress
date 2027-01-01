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

use InvalidArgumentException;
use Middag\WordPress\Support\HookSupport;

/**
 * The options of the WordPress HTTP client, read from the site (WP-012,
 * rule 15).
 *
 * - `cafile` is the bundle WordPress ships
 *   (`ABSPATH . WPINC . '/certificates/ca-bundle.crt'`), so a host with a
 *   stale system bundle works.
 * - `https_ssl_verify` is applied once, when the options are built, with the
 *   bundle path and an empty URL, as `WP_Http` passes it: `false` turns
 *   `verify_peer` and `verify_host` off, another string is the `cafile`.
 * - `timeout` and `max_redirects` default to WordPress's own 5 seconds and 5
 *   hops; `max_duration` is not set.
 * - With `WP_PROXY_HOST` and `WP_PROXY_PORT`, `proxy` is
 *   `http://[user:pass@]host:port` (`WP_PROXY_USERNAME`,
 *   `WP_PROXY_PASSWORD`) and `no_proxy` is `localhost`, the `siteurl` host
 *   and each entry of `WP_PROXY_BYPASS_HOSTS` that is a host or a leading
 *   `*.` wildcard (written `.domain`); an entry with a wildcard elsewhere is
 *   left out, so that host goes through the proxy. Without a proxy,
 *   `no_proxy` is `*`, so the proxy variables of the environment are never
 *   read.
 * - Mutual TLS uses Symfony's own `local_cert`, `local_pk` and `passphrase`
 *   options on the request; no cURL handle is touched.
 *
 * @internal
 */
final readonly class WpHttpOptions
{
    /**
     * @param float $timeout      idle timeout in seconds, WordPress's 5 by default
     * @param int   $maxRedirects redirect hops followed, WordPress's 5 by default
     *
     * @throws InvalidArgumentException when a value is negative
     */
    public function __construct(
        public float $timeout = 5.0,
        public int $maxRedirects = 5,
    ) {
        if ($timeout <= 0.0 || $maxRedirects < 0) {
            throw new InvalidArgumentException('The timeout must be above 0 and the redirect count 0 or more.');
        }
    }

    /**
     * The options of Symfony's client for this site, read now.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        // Read through constant(): WordPress defines both before any plugin loads.
        $bundle = \constant('ABSPATH') . \constant('WPINC') . '/certificates/ca-bundle.crt';
        $options = ['cafile' => $bundle, 'timeout' => $this->timeout, 'max_redirects' => $this->maxRedirects];

        $verify = HookSupport::applyFilters('https_ssl_verify', $bundle, '');

        if ($verify === false) {
            $options['verify_peer'] = false;
            $options['verify_host'] = false;
        } elseif (\is_string($verify) && $verify !== '') {
            $options['cafile'] = $verify;
        }

        $proxy = $this->proxy();

        if ($proxy === null) {
            $options['no_proxy'] = '*';

            return $options;
        }

        $options['proxy'] = $proxy;
        $options['no_proxy'] = implode(',', $this->bypassHosts());

        return $options;
    }

    private function proxy(): ?string
    {
        if (!\defined('WP_PROXY_HOST') || !\defined('WP_PROXY_PORT')) {
            return null;
        }

        $host = (string) \constant('WP_PROXY_HOST');
        $port = (string) \constant('WP_PROXY_PORT');

        if ($host === '' || $port === '') {
            return null;
        }

        if (filter_var($host, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) !== false) {
            $host = '[' . $host . ']';
        }

        $credentials = '';

        if (\defined('WP_PROXY_USERNAME') && \defined('WP_PROXY_PASSWORD')) {
            $credentials = rawurlencode((string) \constant('WP_PROXY_USERNAME')) . ':' . rawurlencode((string) \constant('WP_PROXY_PASSWORD')) . '@';
        }

        return 'http://' . $credentials . $host . ':' . $port;
    }

    /**
     * The hosts that bypass the proxy, as `WP_HTTP_Proxy::send_through_proxy()`
     * names them and as the `no_proxy` option can express them.
     *
     * @return list<string>
     */
    private function bypassHosts(): array
    {
        $hosts = ['localhost'];
        $site = parse_url((string) get_option('siteurl'), \PHP_URL_HOST);

        if (\is_string($site) && $site !== '') {
            $hosts[] = $site;
        }

        if (\defined('WP_PROXY_BYPASS_HOSTS')) {
            foreach (preg_split('|,\s*|', (string) \constant('WP_PROXY_BYPASS_HOSTS')) ?: [] as $entry) {
                $entry = trim($entry);

                if (str_starts_with($entry, '*.')) {
                    $entry = substr($entry, 1);
                }

                if ($entry !== '' && !str_contains($entry, '*') && preg_match('/^[A-Za-z0-9.:_-]+$/', $entry) === 1) {
                    $hosts[] = $entry;
                }
            }
        }

        return array_values(array_unique($hosts));
    }
}
