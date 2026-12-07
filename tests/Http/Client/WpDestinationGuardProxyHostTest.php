<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Client;

use Middag\WordPress\Http\Client\WpDestinationGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * The guard resolves only the site's proxy (WP-012, rule 19): a proxy host
 * other than the one of the proxy the factory gives it is refused by the
 * guard itself, so a client and a guard that disagree about the proxy fail
 * closed without the outer client's refusal.
 *
 * @internal
 */
#[CoversClass(WpDestinationGuard::class)]
final class WpDestinationGuardProxyHostTest extends TestCase
{
    #[Test]
    public function withoutASiteProxyEveryProxyHostIsRefused(): void
    {
        $guard = new WpDestinationGuard(static fn (): array => ['169.254.169.254']);

        foreach (['metadata.internal', 'localhost', 'proxy.example'] as $host) {
            $this->assertRefused($guard, $host);
        }

        $this->assertRefused($guard->withProxy(null), 'proxy.example');
    }

    #[Test]
    public function onlyTheSiteProxyHostIsResolved(): void
    {
        $resolve = static fn (string $host): array => strtolower($host) === 'proxy.example' ? ['10.0.0.8'] : ['169.254.169.254'];

        foreach ([new WpDestinationGuard($resolve, 'http://user:pass@Proxy.Example:3128'), (new WpDestinationGuard($resolve))->withProxy('http://proxy.example.:3128')] as $guard) {
            self::assertSame(['10.0.0.8'], $guard->resolveProxy('proxy.example'));
            self::assertSame(['10.0.0.8'], $guard->resolveProxy('PROXY.example.'));

            foreach (['metadata.internal', 'proxy.example.evil', 'localhost', 'user'] as $host) {
                $this->assertRefused($guard, $host);
            }
        }

        $v6 = new WpDestinationGuard($resolve, 'http://[fd00::8]:3128');
        self::assertSame(['fd00::8'], $v6->resolveProxy('[fd00::8]'));
        $this->assertRefused($v6, 'fd00::9');
    }

    #[Test]
    public function theFirstAddressIsTheOneConnectedToAndAnAnswerWithoutAnAddressIsRefused(): void
    {
        // The framework connects to the first address of the list (FW-023):
        // the guard keeps the resolver's order.
        $ordered = new WpDestinationGuard(static fn (): array => ['10.0.0.9', '10.0.0.8'], 'http://proxy.example:3128');
        self::assertSame(['10.0.0.9', '10.0.0.8'], $ordered->resolveProxy('proxy.example'));

        $empty = new WpDestinationGuard(static fn (): array => [], 'http://proxy.example:3128');

        try {
            $empty->resolveProxy('proxy.example');
            self::fail('A proxy name without an IP address was resolved.');
        } catch (TransportExceptionInterface) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function aSiteProxyAtAMetadataAddressIsRefused(): void
    {
        // WireServer also in its IPv4-mapped, NAT64 and IPv4-compatible forms.
        foreach (['168.63.129.16', '100.100.100.200', '169.254.169.254', '::ffff:168.63.129.16', '64:ff9b::a83f:8110', '::a83f:8110', 'fd00:ec2::254'] as $address) {
            $literal = new WpDestinationGuard(static fn (): array => [], 'http://' . (str_contains($address, ':') ? '[' . $address . ']' : $address) . ':3128');
            $this->assertRefused($literal, $address, 'link-local');
        }

        foreach (['168.63.129.16', 'fd00:ec2::254'] as $address) {
            $named = new WpDestinationGuard(static fn (): array => [$address], 'http://proxy.example:3128');
            $this->assertRefused($named, 'proxy.example', 'link-local');
        }
    }

    private function assertRefused(WpDestinationGuard $guard, string $host, string $reason = 'not the site proxy'): void
    {
        try {
            $guard->resolveProxy($host);
        } catch (TransportExceptionInterface $transportException) {
            self::assertStringContainsString($reason, $transportException->getMessage());

            return;
        }

        self::fail('The proxy host "' . $host . '" was resolved.');
    }
}
