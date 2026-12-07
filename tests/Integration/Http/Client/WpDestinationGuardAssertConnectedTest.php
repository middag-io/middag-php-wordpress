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

use Middag\Framework\Http\Client\GuardedHttpClient;
use Middag\WordPress\Http\Client\WpDestinationGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * WP-012 rule 17 on a real WordPress: the address the transport reports it
 * connected to is refused when private, and the guard keeps no state, so two
 * responses read together never see each other's address.
 *
 * @internal
 */
#[CoversClass(WpDestinationGuard::class)]
final class WpDestinationGuardAssertConnectedTest extends GuardOnWordPressTestCase
{
    #[Test]
    public function refusesPrivateConnectedIpStatelessly(): void
    {
        $guard = new WpDestinationGuard(static fn (): array => ['93.184.215.14']);

        foreach (['127.0.0.1', '10.0.0.7', '169.254.169.254', '::1', '[::1]', 'fd00::1', '::ffff:127.0.0.1', 'not-an-ip'] as $ip) {
            try {
                $guard->assertConnected($ip, 'http://public.test/');
                self::fail($ip . ' was accepted.');
            } catch (TransportException) {
                $this->addToAssertionCount(1);
            }

            // A public address right after a refusal is accepted: no state.
            $guard->assertConnected('93.184.215.14', 'http://public.test/');
        }

        // Through the client: the transport reports a public, a private and
        // a public address again; only the private one is refused.
        $inner = new MockHttpClient(static fn (string $method, string $url): MockResponse => new MockResponse('body', ['primary_ip' => str_contains($url, 'private') ? '10.0.0.9' : '93.184.215.15']));
        $client = new GuardedHttpClient($inner, new WpDestinationGuard(static fn (): array => ['93.184.215.15']));

        $outcome = [];

        foreach (['public-1', 'private', 'public-2'] as $name) {
            try {
                $outcome[$name] = $client->request('GET', 'http://' . self::HOME . '/' . $name)->getContent();
            } catch (TransportExceptionInterface) {
                $outcome[$name] = 'refused';
            }
        }

        ksort($outcome);
        self::assertSame(['private' => 'refused', 'public-1' => 'body', 'public-2' => 'body'], $outcome);
    }
}
