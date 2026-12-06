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

/**
 * A logged-in record is one user meta row keyed by the component and the
 * session token (WP-013, "Where the data lives").
 *
 * @internal
 */
#[CoversClass(WpSessionStorage::class)]
final class WpLoggedInStoreTest extends SessionTestCase
{
    #[Test]
    public function theKeyHashesTheComponentAndTheToken(): void
    {
        $this->visit();
        $token = $this->signIn('alice');
        $storage = $this->storage();
        $this->session($storage)->set('note', 'alice');
        $storage->save();

        $key = WpSessionStorage::metaKey(self::COMPONENT, $token);
        self::assertSame($key, $storage->getId());
        self::assertMatchesRegularExpression('/^_middaglib_session_' . substr(hash('sha256', self::COMPONENT), 0, 8) . '_[0-9a-f]{32}$/D', $key);
        self::assertSame('_middaglib_session_' . substr(hash('sha256', self::COMPONENT), 0, 8) . '_' . substr(hash('sha256', self::COMPONENT . "\0" . get_current_blog_id() . "\0" . $token), 0, 32), $key);
        self::assertSame('alice', $this->loggedInRecord('alice', $token)['data'][WpSessionStorage::bagKey(self::COMPONENT, 'attributes')]['note'] ?? null);
        self::assertNotSame($key, WpSessionStorage::metaKey('session-other', $token), 'another component has another key');
        self::assertNotSame($key, WpSessionStorage::metaKey(self::COMPONENT, $this->signIn('alice')), 'another login has another key');
        // User meta is network-wide: another site of a network has another key.
        self::assertSame($key, WpSessionStorage::metaKey(self::COMPONENT, $token, get_current_blog_id()));
        self::assertNotSame($key, WpSessionStorage::metaKey(self::COMPONENT, $token, get_current_blog_id() + 1), 'another site has another key');
    }

    #[Test]
    public function backslashesSurviveTheRoundTrip(): void
    {
        $value = 'C:\path\to\file "quoted" \\\server\share \u00e9 \n';
        $this->visit();
        $this->signIn('alice');
        $storage = $this->storage();
        $this->session($storage)->set('path', $value);
        $storage->save();
        wp_cache_flush();

        $this->visit();
        self::assertSame($value, $this->session($this->storage())->get('path'));
    }

    #[Test]
    public function theTokenIsNotInTheRow(): void
    {
        $this->visit();
        $token = $this->signIn('alice');
        $storage = $this->storage();
        $this->session($storage)->set('note', 'secret');
        $storage->save();

        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT meta_key, meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key LIKE %s", self::$users['alice'], '_middaglib_session_%'), ARRAY_A);
        self::assertNotEmpty($rows);

        foreach ($rows as $row) {
            self::assertStringNotContainsString($token, $row['meta_key'] . $row['meta_value']);
            self::assertStringNotContainsString((string) $_COOKIE[LOGGED_IN_COOKIE], $row['meta_value']);
        }
    }
}
