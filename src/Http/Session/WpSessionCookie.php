<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Session;

use Symfony\Component\HttpFoundation\Cookie;

/**
 * The signed cookie of an anonymous session of one component (WP-013).
 *
 * The value is `<id>.<signature>`: the id is 40 hex characters from
 * `random_bytes(20)`, issued only by the server, and the signature is
 * `hash_hmac('sha256', 'middaglib-session:<c>:<id>', wp_salt('nonce'))`, under a
 * purpose label of its own so that no other HMAC of the site under the same
 * salt reads as one. The signature is compared with `hash_equals()`. The
 * cookie is a browser-session cookie, `HttpOnly`, `SameSite=Lax`, and
 * `Secure` when `is_ssl()` or the scheme of `home_url()` says https; the flag
 * never reads the Host header.
 *
 * @internal
 */
final readonly class WpSessionCookie
{
    /** The prefix of the cookie name; the component's hash share follows. */
    public const string NAME_PREFIX = '_middaglib_sid_';

    /** The purpose label of the signature. */
    public const string PURPOSE = 'middaglib-session:';

    private const string VALUE_PATTERN = '/^([0-9a-f]{40})\.([0-9a-f]{64})$/D';

    /**
     * @param string $componentHash the first 8 hex characters of the component's sha256
     */
    public function __construct(private string $componentHash) {}

    public function name(): string
    {
        return self::NAME_PREFIX . $this->componentHash;
    }

    /**
     * A new id, from the server only.
     */
    public function issue(): string
    {
        return bin2hex(random_bytes(20));
    }

    /**
     * The cookie value of an id.
     */
    public function value(string $id): string
    {
        return $id . '.' . $this->signature($id);
    }

    /**
     * The id a cookie value carries when its signature holds; null for any
     * other value, which the storage ignores.
     */
    public function verify(string $value): ?string
    {
        if (preg_match(self::VALUE_PATTERN, $value, $match) !== 1) {
            return null;
        }

        return hash_equals($this->signature($match[1]), $match[2]) ? $match[1] : null;
    }

    /**
     * The id of the cookie that the browser sent in this PHP request; null when it
     * has none, or one whose signature does not hold.
     *
     * A login needs it, and its hooks get no request. It is the only cookie that is
     * read here, and the value goes no further than this class (WP-008, rule 24).
     */
    public function idOfTheBrowser(): ?string
    {
        $value = $_COOKIE[$this->name()] ?? null;

        return \is_string($value) ? $this->verify($value) : null;
    }

    /**
     * The cookie that carries `$id`.
     */
    public function cookie(string $id): Cookie
    {
        return $this->build($this->value($id), 0);
    }

    /**
     * The Set-Cookie that removes the cookie from the browser.
     */
    public function expired(): Cookie
    {
        return $this->build('', 1);
    }

    /**
     * Whether the cookie is `Secure`: `is_ssl()` (the server's own HTTPS flag
     * and port) or the scheme of the site's configured home URL. Neither
     * reads the Host or a forwarded header.
     */
    public function secure(): bool
    {
        return is_ssl() || str_starts_with(strtolower(home_url()), 'https://');
    }

    private function build(string $value, int $expire): Cookie
    {
        $path = \defined('COOKIEPATH') && \is_string(COOKIEPATH) && COOKIEPATH !== '' ? COOKIEPATH : '/';
        $domain = \defined('COOKIE_DOMAIN') && \is_string(COOKIE_DOMAIN) && COOKIE_DOMAIN !== '' ? COOKIE_DOMAIN : null;

        return Cookie::create($this->name(), $value, $expire, $path, $domain, $this->secure(), true, false, Cookie::SAMESITE_LAX);
    }

    private function signature(string $id): string
    {
        return hash_hmac('sha256', self::PURPOSE . $this->componentHash . ':' . $id, wp_salt('nonce'));
    }
}
