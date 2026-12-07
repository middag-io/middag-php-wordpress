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
 * WP-012 rule 16, step 2, on a real WordPress: `WP_HTTP_BLOCK_EXTERNAL` (on
 * in the suite's `wp-config.php`), `WP_ACCESSIBLE_HOSTS` with and without a
 * wildcard, and `block_local_requests`. Each case runs in a process of its
 * own, so the constants are defined before WordPress loads.
 *
 * @internal
 */
#[CoversClass(WpDestinationGuard::class)]
final class WpDestinationGuardBlockRequestTest extends GuardOnWordPressTestCase
{
    #[Test]
    public function honoursBlockExternalAccessibleHostsAndLocalFilter(): void
    {
        $url = $this->url('api.allowed.test', '/x');
        // The host is allowed and resolved by the seam, so only step 2 decides.
        $base = ['allow' => ['api.allowed.test', 'localhost'], 'dns' => ['api.allowed.test' => ['127.0.0.1'], 'localhost' => ['127.0.0.1']], 'home' => 'http://api.allowed.test', 'siteurl' => 'http://' . self::HOME];

        $blocked = $this->probe($base + ['url' => $url]);
        self::assertFalse($blocked['ok']);
        self::assertStringContainsString('WP_HTTP_BLOCK_EXTERNAL', (string) $blocked['message']);

        $listed = $this->probe($base + ['url' => $url, 'constants' => ['WP_ACCESSIBLE_HOSTS' => 'other.example, api.allowed.test']]);
        self::assertTrue($listed['ok'], json_encode($listed));

        $wildcard = $this->probe($base + ['url' => $url, 'constants' => ['WP_ACCESSIBLE_HOSTS' => '*.allowed.test']]);
        self::assertTrue($wildcard['ok'], json_encode($wildcard));

        $unlisted = $this->probe($base + ['url' => $url, 'constants' => ['WP_ACCESSIBLE_HOSTS' => 'other.example, *.elsewhere.test']]);
        self::assertFalse($unlisted['ok']);

        self::assertSame(['v4 /x', 'v4 /x'], $this->reached(), 'Only the two listed cases reached the server.');

        // A request to localhost is local for WordPress: block_local_requests decides.
        $local = $this->url('localhost', '/local');
        self::assertTrue($this->probe($base + ['url' => $local])['ok']);
        $refused = $this->probe(['url' => $local, 'filters' => ['block_local_requests' => true]] + $base);
        self::assertFalse($refused['ok']);
        self::assertSame(['v4 /x', 'v4 /x', 'v4 /local'], $this->reached());
    }
}
