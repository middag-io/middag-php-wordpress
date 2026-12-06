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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpClient\Exception\TransportException;

/**
 * WP-012 rule 20 on a real WordPress: a host that
 * `http_request_host_is_external` allows (an `allowed_redirect_hosts` entry,
 * through core's `allowed_http_request_hosts`) skips the address check,
 * except for link-local and cloud-metadata addresses, which stay refused.
 *
 * @internal
 */
#[CoversClass(WpDestinationGuard::class)]
final class WpDestinationGuardLinkLocalTest extends GuardOnWordPressTestCase
{
    private const array LINK_LOCAL = [
        '169.254.169.254', '169.254.1.1', '169.254.255.255', 'fe80::1', 'febf::1', '::ffff:169.254.169.254',
        '::169.254.169.254', '64:ff9b::a9fe:a9fe', 'fd00:ec2::254',
        // The cloud metadata and host-agent addresses outside 169.254/16:
        // Alibaba Cloud, Oracle Cloud (IPv4 and IPv6), Azure's WireServer and
        // AWS EKS Pod Identity over IPv6, GCP and Scaleway over IPv6, with
        // their embedded IPv4 forms.
        '100.100.100.200', '::ffff:100.100.100.200', '::100.100.100.200', '64:ff9b::6464:64c8', '192.0.0.192', '::ffff:192.0.0.192',
        '168.63.129.16', '::ffff:168.63.129.16', 'fd00:c1::a9fe:a9fe', 'fd00:ec2::23', 'FD00:0EC2:0000:0000:0000:0000:0000:0254',
        'fd20:ce::254', 'FD20:00CE:0:0:0:0:0:0254', 'fd00:42::42',
    ];

    /** A zone id is not part of the address: a scoped link-local address is still link-local. */
    private const array SCOPED_OR_UNPARSEABLE = ['fe80::1%eth0', '[fe80::1%25en0]', 'fd00:ec2::254%1', 'not-an-address', ''];

    #[Test]
    public function anAllowedHostIsStillRefusedALinkLocalOrMetadataAddress(): void
    {
        $this->allow([self::HOME]);

        foreach (self::LINK_LOCAL as $address) {
            $guard = new WpDestinationGuard(static fn (): array => [$address]);

            try {
                $guard->pin(self::HOME, $this->url(self::HOME));
                self::fail('pin() accepted ' . $address . ' for an allowed host.');
            } catch (TransportException $transportException) {
                self::assertStringContainsString('link-local', $transportException->getMessage(), $address);
            }

            try {
                $guard->assertConnected($address, $this->url(self::HOME));
                self::fail('assertConnected() accepted ' . $address . ' for an allowed host.');
            } catch (TransportException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach (self::SCOPED_OR_UNPARSEABLE as $address) {
            try {
                (new WpDestinationGuard(static fn (): array => [$address]))->assertConnected($address, $this->url(self::HOME));
                self::fail('assertConnected() accepted ' . $address . ' for an allowed host.');
            } catch (TransportException) {
                $this->addToAssertionCount(1);
            }
        }

        // An allowed metadata literal is refused too.
        $this->allow(['169.254.169.254']);
        $this->assertRefused(fn (): int => $this->client()->request('GET', 'http://169.254.169.254/latest/meta-data/')->getStatusCode(), 'allowed metadata literal');
        self::assertSame([], $this->hits());
    }

    #[Test]
    public function anAllowedHostStillReachesAPrivateAddressOtherThanLinkLocal(): void
    {
        $this->allow([self::HOME]);

        foreach (['127.0.0.1', '10.0.0.5', 'fd12:3456::1', '169.253.255.255', 'fec0::1', '100.100.100.201', '100.64.0.1', '192.0.0.193', '168.63.129.17', 'fd00:ec2::253', 'fd00:c1::1', 'fd20:ce::253', 'fd00:42::43'] as $address) {
            $guard = new WpDestinationGuard(static fn (): array => [$address]);
            self::assertSame($address, $guard->pin(self::HOME, $this->url(self::HOME)));
            $guard->assertConnected($address, $this->url(self::HOME));
        }

        // The zone id is dropped before the address is judged, not taken for a refusal.
        (new WpDestinationGuard(static fn (): array => ['fd12:3456::1']))->assertConnected('fd12:3456::1%eth0', $this->url(self::HOME));
    }

    #[Test]
    public function aMetadataAddressThatLooksPublicIsRefusedForAnyHost(): void
    {
        // 168.63.129.16 is in no private range, so the framework's public
        // check alone would pin it; the guard refuses it with every metadata
        // address, for a host the site does not allow too.
        $guard = new WpDestinationGuard(static fn (): array => ['168.63.129.16']);

        try {
            $guard->pin(self::HOME, $this->url(self::HOME));
            self::fail('pin() accepted 168.63.129.16.');
        } catch (TransportException $transportException) {
            self::assertStringContainsString('cloud metadata', $transportException->getMessage());
        }

        foreach (['168.63.129.16', '[::ffff:168.63.129.16]'] as $address) {
            try {
                $guard->assertConnected($address, $this->url(self::HOME));
                self::fail('assertConnected() accepted ' . $address . '.');
            } catch (TransportException) {
                $this->addToAssertionCount(1);
            }
        }

        $client = $this->client([self::HOME => [['168.63.129.16']]]);
        $this->assertRefused(fn (): int => $client->request('GET', $this->url(self::HOME, '/machine/?comp=goalstate'))->getStatusCode(), 'WireServer by name');
        self::assertSame([], $this->hits());

        // A public address next to it is still pinned as before.
        self::assertSame('93.184.215.14', (new WpDestinationGuard(static fn (): array => ['93.184.215.14']))->pin(self::HOME, $this->url(self::HOME)));
    }
}
