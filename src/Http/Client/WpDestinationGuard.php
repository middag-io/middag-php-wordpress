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

use Closure;
use Middag\Framework\Http\Client\DefaultDestinationGuard;
use Middag\Framework\Http\Client\GuardedHttpClient;
use Middag\Framework\Http\Client\ProxyResolvingDestinationGuardInterface;
use Middag\WordPress\Support\HookSupport;
use Symfony\Component\HttpClient\Exception\TransportException;

/**
 * Where an outgoing request of a WordPress plugin may connect (WP-012,
 * rules 16 to 20), for the framework's {@see GuardedHttpClient}.
 *
 * {@see self::pin()} runs before the first request and before every redirect
 * hop, and refuses at the first of three checks:
 *
 * 1. `wp_http_validate_url()`: a scheme other than http and https, user info,
 *    a host with `:#?[]` (every IPv6 literal), a port outside
 *    `http_allowed_safe_ports`, and a host whose IPv4 address WordPress
 *    calls local;
 * 2. `WP_Http::block_request()`: `WP_HTTP_BLOCK_EXTERNAL`,
 *    `WP_ACCESSIBLE_HOSTS` and `block_local_requests`;
 * 3. the address check WordPress lacks, through the DNS seam: every address
 *    of the host (A and AAAA) must be public in the framework's
 *    {@see DefaultDestinationGuard} sense, so loopback, private, link-local
 *    and cloud-metadata addresses, every IPv6 private range and every IPv6
 *    form that embeds an IPv4 address are refused, by literal and by name.
 *
 * It returns the address it checked, which the client pins through the
 * `resolve` option, so the connection goes where the check looked and DNS is
 * never asked a second time for that hop.
 *
 * `http_request_host_is_external` is the one switch, as for any WordPress
 * request: a host it allows skips the address check of step 3 and of
 * {@see self::assertConnected()}, and is still pinned to the address the
 * seam gives. The link-local ranges and the known cloud metadata and
 * host-agent addresses stay refused for every host, allowed or not:
 * `169.254.0.0/16` (AWS, GCP, Azure, OpenStack and most clouds, AWS ECS
 * and EKS included), `fe80::/10`, `fd00:ec2::254` and `fd00:ec2::23`
 * (AWS over IPv6), `100.100.100.200` (Alibaba Cloud), `192.0.0.192` and
 * `fd00:c1::a9fe:a9fe` (Oracle Cloud), `fd20:ce::254` (GCP over IPv6),
 * `fd00:42::42` (Scaleway over IPv6), `168.63.129.16` (Azure's WireServer,
 * which hands extension settings to a VM and lies outside every private
 * range), each IPv4 one also in its IPv4-mapped, IPv4-compatible and NAT64
 * forms. So an `allowed_redirect_hosts` entry never reaches one of them;
 * a cloud with another address is not covered. An address with a zone id
 * (`fe80::1%eth0`) is judged without it, and one that cannot be parsed is
 * refused. WordPress core hooks `allowed_http_request_hosts` on it, which
 * allows the site's own host and the `allowed_redirect_hosts`; the guard
 * adds no exemption of its own. `WP_HTTP_BLOCK_EXTERNAL` and
 * `WP_ACCESSIBLE_HOSTS` only add refusals. No option, constant or other
 * filter turns the guard off.
 *
 * With a proxy, the client checks the destination through {@see self::pin()}
 * as above but does not pin it, and accepts only the proxy's own addresses
 * from {@see self::resolveProxy()} as the connected address; any other
 * connected address goes through {@see self::assertConnected()}, so a client
 * and a guard that disagree about the proxy fail closed. It resolves only
 * the host of `WP_PROXY_HOST`, a name or an IP literal, and refuses any other
 * proxy host itself, and a proxy address that is link-local or one of the
 * metadata and host-agent addresses above. The proxy is only
 * the site's: {@see WpSiteProxyHttpClient} refuses a `proxy` or `no_proxy`
 * of the caller, which the guarded client would otherwise trust.
 *
 * @internal bound by `WpBootstrap::configure()` through {@see WpHttpClientFactory}
 */
final readonly class WpDestinationGuard implements ProxyResolvingDestinationGuardInterface
{
    /**
     * The cloud metadata and host-agent addresses outside `169.254.0.0/16`:
     * Alibaba Cloud, Oracle Cloud and Azure's WireServer.
     */
    private const array METADATA_IPV4 = ['100.100.100.200', '192.0.0.192', '168.63.129.16'];

    /** The IPv6 ones: AWS IMDS and EKS Pod Identity, Oracle Cloud's IMDS, GCP's metadata server and Scaleway's. */
    private const array METADATA_IPV6 = ['fd00:ec2::254', 'fd00:ec2::23', 'fd00:c1::a9fe:a9fe', 'fd20:ce::254', 'fd00:42::42'];

    /** @var Closure(string): (list<string>|string) */
    private Closure $resolve;

    private DefaultDestinationGuard $addresses;

    /** The host of the site's proxy, the only one {@see self::resolveProxy()} resolves; null without one. */
    private ?string $proxyHost;

    /**
     * @param null|Closure(string): (list<string>|string) $resolve the DNS seam: the addresses of a host name;
     *                                                             the system's A and AAAA records when null
     * @param null|string                                 $proxy   the site's proxy URL, from {@see WpHttpOptions}; null without one
     */
    public function __construct(?Closure $resolve = null, ?string $proxy = null)
    {
        $this->resolve = $resolve ?? $this->systemResolve(...);
        $this->addresses = new DefaultDestinationGuard($this->resolve);
        $host = $proxy === null ? null : parse_url($proxy, \PHP_URL_HOST);
        $this->proxyHost = \is_string($host) && $this->bare($host) !== '' ? $this->bare($host) : null;
    }

    /**
     * The same guard for the site's proxy URL, as the client options carry
     * it: {@see WpHttpClientFactory} gives it the proxy it configures.
     */
    public function withProxy(?string $proxy): self
    {
        return new self($this->resolve, $proxy);
    }

    public function pin(string $host, string $url): string
    {
        if (wp_http_validate_url($url) === false) {
            throw new TransportException(\sprintf('WordPress refuses the URL "%s" (wp_http_validate_url).', $url));
        }

        if (_wp_http_get_object()->block_request($url)) {
            throw new TransportException(\sprintf('WordPress blocks the URL "%s" (WP_HTTP_BLOCK_EXTERNAL, WP_ACCESSIBLE_HOSTS or block_local_requests).', $url));
        }

        if (!$this->allowedPrivate($host, $url)) {
            // A metadata address outside the private ranges (168.63.129.16) passes the public check.
            return $this->refuseMetadata($this->addresses->pin($host, $url), $url);
        }

        // The site allows this host through http_request_host_is_external:
        // its address is not judged, but it is still the one pinned, and it
        // is never a link-local or cloud-metadata address.
        $bare = $this->bare($host);

        if (filter_var($bare, \FILTER_VALIDATE_IP) !== false) {
            return $this->refuseMetadata($bare, $url);
        }

        foreach ((array) ($this->resolve)($bare) as $ip) {
            if (\is_string($ip) && filter_var($ip, \FILTER_VALIDATE_IP) !== false) {
                return $this->refuseMetadata($ip, $url);
            }
        }

        throw new TransportException(\sprintf('Could not resolve host "%s" for "%s".', $bare, $url));
    }

    public function assertConnected(string $ip, string $url): void
    {
        $host = parse_url($url, \PHP_URL_HOST);

        if (!\is_string($host) || !$this->allowedPrivate($host, $url)) {
            $this->addresses->assertConnected($ip, $url);
        }

        $this->refuseMetadata(trim($ip, '[]'), $url);
    }

    /**
     * The addresses of the site's proxy. Any other host is refused, so the
     * guard by itself never trusts a proxy the site did not configure.
     */
    public function resolveProxy(string $host): array
    {
        $bare = $this->bare($host);

        if ($this->proxyHost === null || strcasecmp($bare, $this->proxyHost) !== 0) {
            throw new TransportException(\sprintf('The proxy host "%s" is not the site proxy (WP_PROXY_HOST); a WordPress request connects only through that one.', $bare));
        }

        // The framework refuses link-local, multicast and unspecified proxy
        // addresses; the metadata and host-agent addresses outside those
        // ranges are refused here, as for a destination.
        return array_map(fn (string $ip): string => $this->refuseMetadata($ip, 'proxy ' . $bare), $this->addresses->resolveProxy($bare));
    }

    /**
     * The address, or a refusal when it is link-local (`169.254.0.0/16`,
     * `fe80::/10`), a known cloud metadata or host-agent address
     * ({@see self::METADATA_IPV4}, {@see self::METADATA_IPV6}), either in
     * any IPv6 form that embeds an IPv4 address, or no address at all. A
     * zone id (`%eth0`) is dropped first: it scopes the address, it does not
     * change it.
     */
    private function refuseMetadata(string $ip, string $url): string
    {
        $percent = strpos($ip, '%');
        $binary = @inet_pton($percent === false ? $ip : substr($ip, 0, $percent));

        if ($binary === false) {
            throw new TransportException(\sprintf('The address "%s" of "%s" is not an IP address, so it cannot be checked.', $ip, $url));
        }

        if (\strlen($binary) === 16) {
            if (\in_array($binary, array_map(inet_pton(...), self::METADATA_IPV6), true) || (\ord($binary[0]) === 0xFE && (\ord($binary[1]) & 0xC0) === 0x80)) {
                throw $this->linkLocalRefusal($ip, $url);
            }

            // IPv4-mapped (::ffff:0:0/96), IPv4-compatible (::/96) and NAT64 (64:ff9b::/96).
            if (\in_array(substr($binary, 0, 12), [str_repeat("\0", 10) . "\xFF\xFF", str_repeat("\0", 12), "\x00\x64\xFF\x9B" . str_repeat("\0", 8)], true)) {
                $binary = substr($binary, 12);
            }
        }

        if (\strlen($binary) === 4 && (($binary[0] === "\xA9" && $binary[1] === "\xFE") || \in_array($binary, array_map(inet_pton(...), self::METADATA_IPV4), true))) {
            throw $this->linkLocalRefusal($ip, $url);
        }

        return $ip;
    }

    private function linkLocalRefusal(string $ip, string $url): TransportException
    {
        return new TransportException(\sprintf('The address %s of "%s" is link-local or a cloud metadata address, which no allowance of the site lets a request reach.', $ip, $url));
    }

    private function bare(string $host): string
    {
        return rtrim(trim($host, "[] \t\n\r\0\x0B"), '.');
    }

    /**
     * Whether the site allows this host to be a local one, through the
     * WordPress filter that decides it for every WordPress request. Asked on
     * every call, so the guard keeps no state.
     */
    private function allowedPrivate(string $host, string $url): bool
    {
        $bare = rtrim(trim($host, "[] \t\n\r\0\x0B"), '.');

        return $bare !== '' && HookSupport::applyFilters('http_request_host_is_external', false, $bare, $url) === true;
    }

    /**
     * Every A and AAAA address of the host.
     *
     * @return list<string>
     */
    private function systemResolve(string $host): array
    {
        $addresses = gethostbynamel($host) ?: [];

        foreach (@dns_get_record($host, \DNS_AAAA) ?: [] as $record) {
            if (isset($record['ipv6']) && \is_string($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }

        return $addresses;
    }
}
