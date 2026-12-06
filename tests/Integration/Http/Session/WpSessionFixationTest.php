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

use Middag\WordPress\Http\Session\WpSessionHooks;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Tests\Integration\Http\Session\Fixture\SessionFixtureKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * A cookie planted before the login gives nothing after it (WP-013,
 * "Rotation at login and logout"), through the real wp-login.php.
 *
 * @internal
 */
#[CoversClass(WpSessionHooks::class)]
#[CoversClass(WpSessionStorage::class)]
final class WpSessionFixationTest extends SessionHttpTestCase
{
    #[Test]
    public function aPlantedAnonymousIdIsUselessAfterLogin(): void
    {
        $name = '_middaglib_sid_' . WpSessionStorage::componentHash(SessionFixtureKernel::COMPONENT);

        // The attacker gets an anonymous session of the product and its cookie.
        $this->flashThrough('fixture', 'planted');
        $planted = $this->jar[$name] ?? null;
        self::assertIsString($planted);

        // The victim's browser carries the planted cookie into the login.
        $this->jar = [$name => $planted];
        $login = $this->logInOverHttp('alice');
        self::assertMatchesRegularExpression('/^' . preg_quote($name, '/') . '=deleted;.*Max-Age=0/', (string) $this->setCookie($login, $name), 'wp-login.php expires the anonymous cookie');
        self::assertArrayNotHasKey($name, $this->jar);

        // Planted again after the login: a logged-in request never reads it.
        $this->jar[$name] = $planted;
        self::assertSame([], $this->shared()['flash'], 'the victim does not get the planted data');
        $this->flashThrough('fixture', 'secret');
        $victim = $this->jar;

        $this->jar = [$name => $planted];
        self::assertSame(['success' => ['planted']], $this->shared()['flash'], 'the attacker keeps only its own data');

        $this->jar = $victim;
        self::assertSame(['success' => ['secret']], $this->shared()['flash'], "the victim's data lives in the login's own record");
    }

    #[Test]
    public function identityResolutionPrefersTheLoggedInToken(): void
    {
        $this->visit();
        $anonymous = $this->storage();
        $this->session($anonymous)->set('who', 'anonymous');
        $anonymous->save();
        $value = (string) $anonymous->pendingCookie()?->getValue();

        $token = $this->signIn('alice');
        $request = $this->visit([$this->cookieName() => $value, LOGGED_IN_COOKIE => (string) $_COOKIE[LOGGED_IN_COOKIE]]);
        $storage = $this->storage();
        $session = $this->session($storage);

        self::assertNull($session->get('who'));
        self::assertSame(WpSessionStorage::metaKey(self::COMPONENT, $token), $storage->getId());
        self::assertSame(LOGGED_IN_COOKIE, $storage->getName());
        self::assertTrue($request->cookies->has($this->cookieName()), 'the anonymous cookie is there and ignored');
    }
}
