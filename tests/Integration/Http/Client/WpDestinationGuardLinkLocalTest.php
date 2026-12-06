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
    ];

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

        // An allowed metadata literal is refused too.
        $this->allow(['169.254.169.254']);
        $this->assertRefused(fn (): int => $this->client()->request('GET', 'http://169.254.169.254/latest/meta-data/')->getStatusCode(), 'allowed metadata literal');
        self::assertSame([], $this->hits());
    }

    #[Test]
    public function anAllowedHostStillReachesAPrivateAddressOtherThanLinkLocal(): void
    {
        $this->allow([self::HOME]);

        foreach (['127.0.0.1', '10.0.0.5', 'fd12:3456::1', '169.253.255.255', 'fec0::1'] as $address) {
            $guard = new WpDestinationGuard(static fn (): array => [$address]);
            self::assertSame($address, $guard->pin(self::HOME, $this->url(self::HOME)));
            $guard->assertConnected($address, $this->url(self::HOME));
        }
    }
}
