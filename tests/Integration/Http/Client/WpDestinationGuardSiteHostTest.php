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

/**
 * WP-012 rule 20: the site's own host reaches a private address only
 * through WordPress core's own callback on `http_request_host_is_external`
 * (`allowed_http_request_hosts`), and is still pinned to the checked answer;
 * the guard adds no exemption of its own.
 *
 * @internal
 */
#[CoversClass(WpDestinationGuard::class)]
final class WpDestinationGuardSiteHostTest extends GuardOnWordPressTestCase
{
    #[Test]
    public function theSiteHostIsAllowedOnlyThroughTheWordPressFilter(): void
    {
        $client = $this->client([self::HOME => ['127.0.0.1']]);
        $this->assertRefused(fn (): int => $client->request('GET', $this->url(self::HOME, '/without'))->getStatusCode(), 'without the core callback');

        $this->restoreTheSiteHostAllowance();
        $calls = [];
        $client = $this->client([self::HOME => ['::1', '127.0.0.1']], $calls);

        self::assertSame('ok v6', $client->request('GET', $this->url(self::HOME, '/with'))->getContent());
        self::assertSame(['v6 /with'], $this->reached());
        self::assertSame([self::HOME => 1], $calls);

        // Another name the system resolves to loopback stays refused.
        $this->assertRefused(static fn (): int => $client->request('GET', 'http://localhost:' . self::$port . '/')->getStatusCode(), 'localhost');
    }
}
