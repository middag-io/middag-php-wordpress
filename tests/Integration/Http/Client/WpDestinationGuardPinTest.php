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
use ReflectionProperty;
use Symfony\Contracts\HttpClient\Exception\RedirectionExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Throwable;

/**
 * WP-012 rule 16 on a real WordPress with real curl: the address the guard
 * checked is the one the connection goes to, on the first request and on
 * every redirect hop, so a DNS answer given after the check (rebinding) is
 * never connected to.
 *
 * @internal
 */
#[CoversClass(WpDestinationGuard::class)]
final class WpDestinationGuardPinTest extends GuardOnWordPressTestCase
{
    #[Test]
    public function pinsTheCheckedAddressOnEveryHop(): void
    {
        // The system cannot resolve the home host, so a hop that reaches a
        // server was connected to the address the seam answered for it. The
        // site allows the host, so loopback answers are not refused.
        $this->allow([self::HOME]);
        $calls = [];
        $client = $this->client([self::HOME => ['127.0.0.1', '::1', '127.0.0.1']], $calls);

        $response = $client->request('GET', $this->url(self::HOME, '/redirect?to=' . rawurlencode($this->url(self::HOME, '/redirect?to=' . rawurlencode($this->url(self::HOME, '/final'))))));

        self::assertSame('ok v4', $response->getContent());
        self::assertSame(['v4 /redirect?to=' . rawurlencode($this->url(self::HOME, '/redirect?to=' . rawurlencode($this->url(self::HOME, '/final')))), 'v6 /redirect?to=' . rawurlencode($this->url(self::HOME, '/final')), 'v4 /final'], $this->reached());
        self::assertSame([self::HOME => 3], $calls, 'The seam is asked once per hop, never a second time for one hop.');

        // A resolve option of the caller never chooses the address.
        file_put_contents($this->logFile(), '');
        $pinned = $this->client([self::HOME => ['127.0.0.1']]);

        try {
            $pinned->request('GET', $this->url(self::HOME, '/caller'), ['resolve' => [self::HOME => '::1']])->getContent();
        } catch (Throwable) {
            // Refusing the option is allowed; forwarding it is not.
        }

        self::assertNotContains('v6 /caller', $this->reached());
    }

    #[Test]
    public function aNameThatIsPublicAtTheCheckNeverConnectsToTheLaterPrivateAnswer(): void
    {
        // Rebinding: the first answer is public, every later one loopback.
        // The connection goes to the public address that was checked (it
        // fails here: nothing answers on that port), never to the loopback
        // servers, and the seam is asked once.
        $calls = [];
        $client = $this->client([self::HOME => ['93.184.215.14', '127.0.0.1']], $calls, 1.0);

        try {
            $client->request('GET', $this->url(self::HOME, '/rebound'), ['max_duration' => 2.0])->getStatusCode();
        } catch (TransportExceptionInterface) {
            // Expected: the public address does not answer on the test port.
        }

        self::assertSame([], $this->hits(), 'A loopback server got the request: the later DNS answer was used.');
        self::assertSame([self::HOME => 1], $calls);
    }

    #[Test]
    public function aRedirectToAPrivateAddressAfterAnAllowedHopIsRefused(): void
    {
        // The first hop is the site's allowed internal host; the next one is
        // not allowed, so its address is judged again.
        $this->allow(['localhost']);
        $port = self::$port;

        foreach ([
            'http://127.0.0.1:' . $port . '/final',
            'http://169.254.169.254/latest/meta-data/',
            'http://[::1]:' . $port . '/final',
            'http://[::ffff:127.0.0.1]:' . $port . '/final',
            'http://10.0.0.1/',
            $this->url(self::HOME, '/final'),
            'file:///etc/passwd',
            'gopher://127.0.0.1:' . $port . '/_x',
            'ftp://127.0.0.1:' . $port . '/x',
            'dict://127.0.0.1:' . $port . '/x',
        ] as $target) {
            file_put_contents($this->logFile(), '');
            $client = $this->client(['localhost' => ['127.0.0.1'], self::HOME => ['127.0.0.1']]);

            try {
                $client->request('GET', $this->url('localhost', '/redirect?to=' . rawurlencode($target)))->getContent();
                self::fail('The redirect to ' . $target . ' was followed.');
            } catch (RedirectionExceptionInterface|TransportExceptionInterface) {
                // Refused, or the 3xx returned unfollowed.
            }

            self::assertSame(['v4 /redirect?to=' . rawurlencode($target)], $this->reached(), $target);
        }
    }

    private function logFile(): string
    {
        return (string) (new ReflectionProperty(GuardOnWordPressTestCase::class, 'log'))->getValue();
    }
}
