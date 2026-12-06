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

use Middag\WordPress\Http\Session\WpSessionStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use WP_Session_Tokens;

/**
 * A logged-in record expires with the WordPress session token (WP-013,
 * "Expiry and garbage collection").
 *
 * @internal
 */
#[CoversClass(WpSessionStorage::class)]
final class WpLoggedInExpiryTest extends SessionTestCase
{
    #[Test]
    public function expIsTheTokenExpiry(): void
    {
        $this->visit();
        $token = $this->signIn('alice');
        $storage = $this->storage();
        $this->session($storage)->set('note', 'x');
        $storage->save();

        $expiration = WP_Session_Tokens::get_instance(self::$users['alice'])->get($token)['expiration'] ?? null;
        self::assertIsInt($expiration);
        self::assertSame($expiration, $this->loggedInRecord('alice', $token)['exp'] ?? null);
    }

    #[Test]
    public function anExpiredRowIsIgnoredAndDeleted(): void
    {
        $this->visit();
        $token = $this->signIn('alice');
        $key = WpSessionStorage::metaKey(self::COMPONENT, $token);
        $attributes = WpSessionStorage::bagKey(self::COMPONENT, 'attributes');
        update_user_meta(self::$users['alice'], $key, wp_slash((string) json_encode(['v' => 1, 'exp' => time() - 1, 'created' => time() - 100, 'data' => [$attributes => ['note' => 'stale']]])));

        self::assertNull($this->session($this->storage())->get('note'));
        self::assertNull($this->loggedInRecord('alice', $token), 'the expired row is deleted when read');
    }
}
