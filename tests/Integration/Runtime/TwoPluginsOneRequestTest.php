<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Runtime;

use Middag\WordPress\Http\Session\WpSessionCookie;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Integration\Http\Session\Fixture\OtherSessionKernel;
use Middag\WordPress\Tests\Integration\Http\Session\Fixture\SessionFixtureKernel;
use Middag\WordPress\Tests\Integration\Http\Session\SessionHttpTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * Two plugins on the kernel in one request keep separate sessions: records,
 * cookies and flash (WP-011, WP-013), over real HTTP on one WordPress.
 *
 * @internal
 */
#[CoversClass(WpKernel::class)]
#[CoversClass(WpSessionStorage::class)]
final class TwoPluginsOneRequestTest extends SessionHttpTestCase
{
    private const string FIXTURE = SessionFixtureKernel::COMPONENT;

    private const string OTHER = OtherSessionKernel::COMPONENT;

    #[Test]
    public function sessionsOfTwoPluginsDoNotMix(): void
    {
        $token = $this->logInJar('alice');
        $this->flashThrough('fixture', 'for-fixture');
        $this->flashThrough('other', 'for-other');

        $fixture = $this->loggedInRecord('alice', $token, self::FIXTURE);
        $other = $this->loggedInRecord('alice', $token, self::OTHER);
        self::assertSame(['_middaglib_session-fixture_attributes', '_middaglib_session-fixture_flashes', '_sf2_meta'], array_keys($fixture['data'] ?? []));
        self::assertSame(['_middaglib_session-other_attributes', '_middaglib_session-other_flashes', '_sf2_meta'], array_keys($other['data'] ?? []));
        self::assertNotSame(WpSessionStorage::metaKey(self::FIXTURE, $token), WpSessionStorage::metaKey(self::OTHER, $token));

        // One request, both plugins: each reads its own record.
        $both = $this->http('GET', '/session/both/page');
        $pages = json_decode($both['body'], true);
        self::assertSame(['success' => ['for-fixture']], $pages[self::FIXTURE]['flash'] ?? null);
        self::assertSame(['success' => ['for-other']], $pages[self::OTHER]['flash'] ?? null);
    }

    #[Test]
    public function eachPluginHasItsOwnAnonymousCookie(): void
    {
        $response = $this->http('POST', '/session/both/flash', ['text' => 'anonymous', '_wpnonce' => $this->nonce('fixture')], ['X-WP-Nonce: ' . $this->nonce('other')]);
        self::assertSame(303, $response['status'], $response['body']);

        $fixtureName = '_middaglib_sid_' . WpSessionStorage::componentHash(self::FIXTURE);
        $otherName = '_middaglib_sid_' . WpSessionStorage::componentHash(self::OTHER);
        self::assertArrayHasKey($fixtureName, $response['cookies']);
        self::assertArrayHasKey($otherName, $response['cookies']);
        self::assertNotSame($fixtureName, $otherName);
        self::assertNotSame($this->jar[$fixtureName], $this->jar[$otherName]);

        $fixtureCookie = new WpSessionCookie(WpSessionStorage::componentHash(self::FIXTURE));
        $otherCookie = new WpSessionCookie(WpSessionStorage::componentHash(self::OTHER));
        self::assertNotNull($fixtureCookie->verify($this->jar[$fixtureName]));
        self::assertNull($otherCookie->verify($this->jar[$fixtureName]), "one plugin's cookie is no cookie of the other");
        self::assertNull($fixtureCookie->verify($this->jar[$otherName]));

        // A cookie of one plugin under the other's name is ignored there.
        $this->jar[$otherName] = $this->jar[$fixtureName];
        self::assertSame([], $this->shared('other')['flash']);
        self::assertSame(['success' => ['anonymous']], $this->shared('fixture')['flash']);
    }

    #[Test]
    public function flashOfOneProductIsNotConsumedByTheOther(): void
    {
        $this->logInJar('bob');
        $this->flashThrough('fixture', 'a');
        $this->flashThrough('other', 'b');

        self::assertSame(['success' => ['a']], $this->shared('fixture')['flash']);
        self::assertSame(['success' => ['b']], $this->shared('other')['flash'], 'reading the first product left the second one alone');
        self::assertSame([], $this->shared('fixture')['flash']);
        self::assertSame([], $this->shared('other')['flash']);
    }
}
