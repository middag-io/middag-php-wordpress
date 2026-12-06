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
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * The guard resolves only the site's proxy (WP-012, rule 19): a proxy host
 * other than `WP_PROXY_HOST` is refused by the guard itself, so a client and
 * a guard that disagree about the proxy fail closed without the outer
 * client's refusal.
 *
 * @internal
 */
#[CoversClass(WpDestinationGuard::class)]
final class WpDestinationGuardProxyHostTest extends TestCase
{
    #[Test]
    #[RunInSeparateProcess]
    public function withoutASiteProxyEveryProxyHostIsRefused(): void
    {
        $guard = new WpDestinationGuard(static fn (): array => ['169.254.169.254']);

        foreach (['metadata.internal', 'localhost', 'proxy.example'] as $host) {
            $this->assertRefused($guard, $host);
        }
    }

    #[Test]
    #[RunInSeparateProcess]
    public function onlyTheSiteProxyHostIsResolved(): void
    {
        \define('WP_PROXY_HOST', 'Proxy.Example');
        \define('WP_PROXY_PORT', '3128');

        $guard = new WpDestinationGuard(static fn (string $host): array => strtolower($host) === 'proxy.example' ? ['10.0.0.8'] : ['169.254.169.254']);

        self::assertSame(['10.0.0.8'], $guard->resolveProxy('proxy.example'));
        self::assertSame(['10.0.0.8'], $guard->resolveProxy('PROXY.example.'));

        foreach (['metadata.internal', 'proxy.example.evil', 'localhost'] as $host) {
            $this->assertRefused($guard, $host);
        }
    }

    private function assertRefused(WpDestinationGuard $guard, string $host): void
    {
        try {
            $guard->resolveProxy($host);
        } catch (TransportExceptionInterface $transportException) {
            self::assertStringContainsString('not the site proxy', $transportException->getMessage());

            return;
        }

        self::fail('The proxy host "' . $host . '" was resolved.');
    }
}
