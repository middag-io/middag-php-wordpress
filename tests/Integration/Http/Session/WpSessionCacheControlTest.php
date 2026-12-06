<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Session;

use Middag\WordPress\Http\Session\WpSessionResponseListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * A response that used the session leaves PHP with one private
 * `Cache-Control` (WP-013, "Cache-Control"), read from the headers the
 * server sent after WordPress queued its own.
 *
 * @internal
 */
#[CoversClass(WpSessionResponseListener::class)]
final class WpSessionCacheControlTest extends SessionHttpTestCase
{
    #[Test]
    public function oneCacheControlHeaderLeavesPhp(): void
    {
        $this->logInJar('alice');

        foreach (['/page', '/cacheable'] as $path) {
            $response = $this->page('fixture', 'GET', $path);

            self::assertCount(1, $response['headers']['cache-control'] ?? [], $path . ': the value nocache_headers() queued is replaced, not repeated');
        }
    }

    #[Test]
    public function theDirectivesArePrivateMustRevalidateMaxAgeZero(): void
    {
        $this->logInJar('alice');

        self::assertSame(['max-age=0', 'must-revalidate', 'private'], $this->directives($this->page('fixture', 'GET', '/page')));
    }

    #[Test]
    public function aLongerMaxAgeIsReplaced(): void
    {
        $this->logInJar('alice');
        $response = $this->page('fixture', 'GET', '/cacheable');

        self::assertSame(['max-age=0', 'must-revalidate', 'private'], $this->directives($response));
        self::assertLessThanOrEqual(time(), strtotime($response['headers']['expires'][0] ?? 'tomorrow'));
    }

    #[Test]
    public function theOptOutHeaderIsHonouredAndRemoved(): void
    {
        $this->logInJar('alice');
        $response = $this->page('fixture', 'GET', '/cacheable?optout=1');

        self::assertArrayNotHasKey('symfony-session-noautocachecontrol', $response['headers']);
        self::assertSame(['max-age=3600', 'public'], $this->directives($response));
    }

    #[Test]
    public function theCookieResponseIsNeverPublic(): void
    {
        $response = $this->page('fixture', 'POST', '/flash', ['text' => 'x', '_wpnonce' => $this->nonce()]);

        self::assertSame(303, $response['status']);
        self::assertNotSame([], array_filter(array_keys($response['cookies']), static fn (string $name): bool => str_starts_with($name, '_middaglib_sid_')));
        self::assertContains('private', $this->directives($response));
        self::assertNotContains('public', $this->directives($response));
        self::assertCount(1, $response['headers']['cache-control'] ?? []);
    }

    #[Test]
    public function aFreshCookieUnderTheOptOutIsNeverPublic(): void
    {
        $response = $this->page('fixture', 'GET', '/cacheable?optout=1&write=1');

        self::assertSame(200, $response['status']);
        self::assertNotSame([], array_filter(array_keys($response['cookies']), static fn (string $name): bool => str_starts_with($name, '_middaglib_sid_')));
        self::assertContains('private', $this->directives($response));
        self::assertNotContains('public', $this->directives($response));
        self::assertCount(1, $response['headers']['cache-control'] ?? []);

        // Without a fresh cookie the route's own directives stand.
        $again = $this->page('fixture', 'GET', '/cacheable?optout=1');
        self::assertSame([], array_filter(array_keys($again['cookies']), static fn (string $name): bool => str_starts_with($name, '_middaglib_sid_')));
        self::assertSame(['max-age=3600', 'public'], $this->directives($again));
    }

    /**
     * @param array{headers: array<string, list<string>>} $response
     *
     * @return list<string>
     */
    private function directives(array $response): array
    {
        $directives = array_map(static fn (string $directive): string => strtolower(trim($directive)), explode(',', implode(',', $response['headers']['cache-control'] ?? [])));
        sort($directives);

        return $directives;
    }
}
