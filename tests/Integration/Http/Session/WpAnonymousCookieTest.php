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

use Middag\WordPress\Http\Session\WpSessionCookie;
use Middag\WordPress\Http\Session\WpSessionStorage;
use PhpToken;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The anonymous cookie: signed with `wp_salt('nonce')` under its purpose
 * label, compared in constant time, `HttpOnly`, `SameSite=Lax`, `Secure` from
 * the server and the configured home URL only (WP-013, "Where the data
 * lives").
 *
 * @internal
 */
#[CoversClass(WpSessionCookie::class)]
#[CoversClass(WpSessionStorage::class)]
final class WpAnonymousCookieTest extends SessionTestCase
{
    #[Test]
    public function theCookieAttributes(): void
    {
        $cookie = $this->issue();

        self::assertSame($this->cookieName(), $cookie->getName());
        self::assertMatchesRegularExpression('/^[0-9a-f]{40}\.[0-9a-f]{64}$/D', (string) $cookie->getValue());
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame(Cookie::SAMESITE_LAX, $cookie->getSameSite());
        self::assertSame(0, $cookie->getExpiresTime(), 'a browser-session cookie');
        self::assertSame(COOKIEPATH, $cookie->getPath());
        self::assertNull($cookie->getDomain());
        self::assertFalse($cookie->isRaw());
    }

    #[Test]
    public function secureFollowsIsSslOrTheHomeUrlScheme(): void
    {
        self::assertFalse($this->issue()->isSecure(), 'http home, no HTTPS');

        $_SERVER['HTTPS'] = 'on';
        self::assertTrue($this->issue()->isSecure(), 'is_ssl()');
        unset($_SERVER['HTTPS']);

        add_filter('home_url', static fn (string $url): string => set_url_scheme($url, 'https'));
        self::assertTrue($this->issue()->isSecure(), 'an https home URL');
    }

    #[Test]
    public function aForgedHostHeaderNeverLowersSecure(): void
    {
        add_filter('home_url', static fn (string $url): string => set_url_scheme($url, 'https'));
        $saved = $_SERVER;
        $_SERVER['HTTP_HOST'] = 'evil.example';
        $_SERVER['SERVER_NAME'] = 'evil.example';
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'http';
        $_SERVER['HTTP_X_FORWARDED_HOST'] = 'evil.example';
        $_SERVER['HTTP_FORWARDED'] = 'proto=http;host=evil.example';
        $_SERVER['SERVER_PORT'] = '80';

        try {
            $this->visit();
            $request = $this->stack->getMainRequest();
            self::assertNotNull($request);
            $request->headers->set('Host', 'evil.example');
            $request->headers->set('X-Forwarded-Proto', 'http');

            self::assertTrue($this->issue(false)->isSecure());
        } finally {
            $_SERVER = $saved;
        }
    }

    #[Test]
    public function aBadSignatureIsIgnoredAndANewIdIsIssued(): void
    {
        $value = (string) $this->issue()->getValue();
        [$id, $signature] = explode('.', $value);
        $flipped = $id . '.' . substr($signature, 0, -1) . (str_ends_with($signature, '0') ? '1' : '0');
        $otherComponent = (new WpSessionCookie(WpSessionStorage::componentHash('session-other')))->value($id);
        $otherSalt = $id . '.' . hash_hmac('sha256', WpSessionCookie::PURPOSE . WpSessionStorage::componentHash(self::COMPONENT) . ':' . $id, wp_salt('auth'));

        foreach (['flipped' => $flipped, 'another component' => $otherComponent, 'another salt' => $otherSalt, 'client id' => str_repeat('a', 40) . '.' . str_repeat('b', 64), 'shape' => $id, 'upper' => strtoupper($value)] as $case => $forged) {
            $this->visit([$this->cookieName() => $forged]);
            $storage = $this->storage();
            $session = $this->session($storage);
            self::assertNull($session->get('note'), $case);
            $session->set('note', 'new');
            $storage->save();
            $issued = $storage->pendingCookie();

            self::assertNotNull($issued, $case . ': a new cookie is issued');
            self::assertNotSame($id, $this->idOf((string) $issued->getValue()), $case);
            self::assertSame('first', $this->anonymousRecord($id)['data'][WpSessionStorage::bagKey(self::COMPONENT, 'attributes')]['note'] ?? null, $case . ': the record of the id is untouched');
        }
    }

    #[Test]
    public function theComparisonIsConstantTime(): void
    {
        $method = new ReflectionMethod(WpSessionCookie::class, 'verify');
        $lines = \array_slice(file((string) $method->getFileName()) ?: [], $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);
        $calls = [];
        $operators = [];

        foreach (PhpToken::tokenize('<?php ' . implode('', $lines)) as $token) {
            if ($token->is(T_STRING)) {
                $calls[] = strtolower($token->text);
            }

            if ($token->is([T_IS_EQUAL, T_IS_IDENTICAL, T_IS_NOT_EQUAL, T_IS_NOT_IDENTICAL, T_SPACESHIP])) {
                $operators[] = $token->text;
            }
        }

        self::assertContains('hash_equals', $calls, 'the signature is compared with hash_equals()');
        self::assertSame([], array_intersect($calls, ['strcmp', 'strcasecmp', 'strncmp', 'substr_compare', 'in_array', 'array_search']), 'no comparison that stops at the first difference');
        self::assertSame(['!=='], $operators, 'the one operator compares the preg_match() result, never the signature');

        // Every byte decides: a signature off in its last character is refused.
        $cookie = new WpSessionCookie(WpSessionStorage::componentHash(self::COMPONENT));
        $value = $cookie->value(str_repeat('c', 40));
        self::assertSame(str_repeat('c', 40), $cookie->verify($value));
        self::assertNull($cookie->verify(substr($value, 0, -1) . (str_ends_with($value, 'f') ? 'e' : 'f')));
        self::assertNull($cookie->verify(substr($value, 0, 41) . (str_starts_with(substr($value, 41), 'f') ? 'e' : 'f') . substr($value, 42)));
    }

    /**
     * Saves a new anonymous session (its first record) and returns its cookie.
     */
    private function issue(bool $visit = true): Cookie
    {
        if ($visit) {
            $this->visit();
        }

        $storage = $this->storage();
        $this->session($storage)->set('note', 'first');
        $storage->save();
        $cookie = $storage->pendingCookie();
        self::assertNotNull($cookie);

        return $cookie;
    }
}
