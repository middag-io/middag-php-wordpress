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
 * WP-012 rule 16, step 3, on a real WordPress: loopback, private,
 * link-local and cloud-metadata addresses and every private IPv6 range are
 * refused by literal and by name, with the system resolver and with the
 * answers of the DNS seam, and no server gets the request.
 *
 * @internal
 */
#[CoversClass(WpDestinationGuard::class)]
final class WpDestinationGuardRangesTest extends GuardOnWordPressTestCase
{
    #[Test]
    public function refusesMetadataLoopbackAndIpv6Private(): void
    {
        $client = $this->client();
        $port = self::$port;

        // By literal, with the system resolver: the address is the host.
        foreach ([
            '127.0.0.1:' . $port, '127.8.8.8:' . $port, '0.0.0.0:' . $port, '10.0.0.1', '172.16.0.1', '192.168.1.1', '100.64.0.1',
            '169.254.169.254', '169.254.1.1', '[::1]:' . $port, '[::ffff:127.0.0.1]:' . $port, '[::ffff:169.254.169.254]',
            '[fc00::1]', '[fd12:3456::1]', '[fe80::1]', '[64:ff9b::7f00:1]', '[2002:7f00:1::]',
            // Numeric forms curl reads as 127.0.0.1.
            '2130706433:' . $port, '0x7f000001:' . $port, '0177.0.0.1:' . $port, '127.1:' . $port,
        ] as $authority) {
            $this->assertRefused(static fn (): int => $client->request('GET', 'http://' . $authority . '/latest/meta-data/')->getStatusCode(), 'literal ' . $authority);
        }

        // By name, with the system resolver.
        $this->assertRefused(static fn (): int => $client->request('GET', 'http://localhost:' . $port . '/')->getStatusCode(), 'localhost');

        // By name, through the DNS seam, for the home host, whose address
        // WordPress itself does not check: the guard's check is the one.
        foreach ([
            '127.0.0.1', '169.254.169.254', '10.1.2.3', '172.31.255.255', '192.168.0.10', '100.100.100.200', '0.0.0.0',
            '::1', 'fc00::1', 'fd00:ec2::254', 'fe80::1', '::ffff:127.0.0.1', '::ffff:169.254.169.254', '::ffff:10.0.0.1', '64:ff9b::a9fe:a9fe',
            ['93.184.215.14', '127.0.0.1'],
            ['2606:2800:21f:cb07:6820:80da:af6b:8b2c', 'fd00::1'],
        ] as $answer) {
            $named = $this->client([self::HOME => [$answer]]);
            $this->assertRefused(fn (): int => $named->request('GET', $this->url(self::HOME))->getStatusCode(), 'name answering ' . json_encode($answer));

            // The check itself refuses, before any connection: the address
            // check of the connected address is a second layer, not this one.
            try {
                (new WpDestinationGuard(static fn (): array => (array) $answer))->pin(self::HOME, $this->url(self::HOME));
                self::fail('pin() accepted ' . json_encode($answer));
            } catch (TransportException) {
                $this->addToAssertionCount(1);
            }
        }

        self::assertSame([], $this->hits());

        // The refusals are the guard's: the same name, allowed by the site,
        // reaches the loopback server it answers.
        $this->allow([self::HOME]);
        $allowed = $this->client([self::HOME => ['127.0.0.1']]);
        self::assertSame('ok v4', $allowed->request('GET', $this->url(self::HOME, '/allowed'))->getContent());
        self::assertSame(['v4 /allowed'], $this->reached());
    }
}
