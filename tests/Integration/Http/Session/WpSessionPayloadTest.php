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

use Middag\WordPress\Exception\WordPressAdapterException;
use Middag\WordPress\Exception\WpSessionPayloadException;
use Middag\WordPress\Http\Session\WpSessionCookie;
use Middag\WordPress\Http\Session\WpSessionStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use stdClass;

/**
 * The record is JSON, bounded, under the product's bag keys (WP-013, "Where
 * the data lives").
 *
 * @internal
 */
#[CoversClass(WpSessionStorage::class)]
#[CoversClass(WpSessionPayloadException::class)]
final class WpSessionPayloadTest extends SessionTestCase
{
    #[Test]
    public function theRecordIsJson(): void
    {
        $this->visit();
        $token = $this->signIn('alice');
        $storage = $this->storage();
        $this->session($storage)->set('list', ['a' => 1, 'b' => [true, null, 1.5]]);
        $storage->save();
        wp_cache_flush();

        $raw = get_user_meta(self::$users['alice'], WpSessionStorage::metaKey(self::COMPONENT, $token), true);
        self::assertIsString($raw);
        self::assertStringStartsWith('{"v":1,"exp":', $raw);
        self::assertFalse(is_serialized($raw), 'no PHP serialization');
        self::assertSame(['a' => 1, 'b' => [true, null, 1.5]], json_decode($raw, true, 64, JSON_THROW_ON_ERROR)['data'][WpSessionStorage::bagKey(self::COMPONENT, 'attributes')]['list']);

        // A PHP-serialized record planted in the store is never unserialized.
        $planted = ['v' => 1, 'exp' => time() + 3600, 'created' => time(), 'data' => [WpSessionStorage::bagKey(self::COMPONENT, 'attributes') => ['list' => 'from a serialized record']]];
        update_user_meta(self::$users['alice'], WpSessionStorage::metaKey(self::COMPONENT, $token), serialize($planted));
        wp_cache_flush();
        $this->visit();
        self::assertNull($this->session($this->storage())->get('list'));
    }

    #[Test]
    public function anObjectIsRefused(): void
    {
        $this->visit();
        $this->signIn('alice');

        foreach (['an object' => new stdClass(), 'a nested object' => ['deep' => [new stdClass()]], 'a resource' => fopen('php://memory', 'r'), 'not finite' => INF] as $case => $value) {
            $storage = $this->storage();
            $this->session($storage)->set('bad', $value);

            try {
                $storage->save();
                self::fail($case . ' is refused');
            } catch (WpSessionPayloadException $exception) {
                self::assertStringContainsString('JSON cannot carry', $exception->getMessage(), $case);
            }
        }
    }

    #[Test]
    public function aRecordOverTheLimitIsRefused(): void
    {
        $this->visit();
        $this->signIn('alice');
        $storage = $this->storage(arguments: ['maxPayloadBytes' => 2048]);
        $this->session($storage)->set('big', str_repeat('x', 2048));

        $this->expectException(WpSessionPayloadException::class);
        $this->expectExceptionMessageMatches('/^The session record is \d+ bytes, over the limit of 2048;/');
        $storage->save();
    }

    #[Test]
    public function aRefusedSaveWritesNothing(): void
    {
        $this->visit();
        $token = $this->signIn('alice');
        $storage = $this->storage();
        $this->session($storage)->set('note', 'before');
        $storage->save();

        $this->visit();
        $refused = $this->storage(arguments: ['maxPayloadBytes' => 2048]);
        $session = $this->session($refused);
        $session->set('note', 'after');
        $session->set('big', str_repeat('x', 4096));

        try {
            $refused->save();
            self::fail('over the limit');
        } catch (WpSessionPayloadException) {
            self::assertSame('before', $this->loggedInRecord('alice', $token)['data'][WpSessionStorage::bagKey(self::COMPONENT, 'attributes')]['note'] ?? null);
        }
    }

    #[Test]
    public function anAnonymousRecordHasTheSmallerLimit(): void
    {
        $text = str_repeat('y', 8192);

        $this->visit();
        $anonymous = $this->storage();
        $this->session($anonymous)->set('big', $text);

        try {
            $anonymous->save();
            self::fail('8192 bytes is the anonymous limit');
        } catch (WpSessionPayloadException $wpSessionPayloadException) {
            self::assertStringContainsString('over the limit of 8192', $wpSessionPayloadException->getMessage());
            self::assertNull($anonymous->pendingCookie(), 'no cookie for a refused record');
        }

        $this->signIn('alice');
        $this->visit();
        $loggedIn = $this->storage();
        $this->session($loggedIn)->set('big', $text);
        $loggedIn->save();
        self::assertSame($text, $this->session($loggedIn)->get('big'));
    }

    #[Test]
    public function theBagKeysAreTheProducts(): void
    {
        $this->visit();
        $token = $this->signIn('alice');
        $storage = $this->storage();
        $session = $this->session($storage);
        $session->set('note', 'x');
        $session->getFlashBag()->add('info', 'y');
        $storage->save();

        self::assertSame(
            ['_middaglib_session-test_attributes', '_middaglib_session-test_flashes', '_sf2_meta'],
            array_keys($this->loggedInRecord('alice', $token)['data'] ?? []),
        );
        self::assertSame('_middaglib_acme_flashes', WpSessionStorage::bagKey('acme', 'flashes'));
    }

    #[Test]
    public function theHmacCarriesItsPurposeLabel(): void
    {
        $component = WpSessionStorage::componentHash(self::COMPONENT);
        $id = str_repeat('d', 40);
        $cookie = new WpSessionCookie($component);

        self::assertSame($id . '.' . hash_hmac('sha256', 'middaglib-session:' . $component . ':' . $id, wp_salt('nonce')), $cookie->value($id));
        self::assertNull($cookie->verify($id . '.' . hash_hmac('sha256', $id, wp_salt('nonce'))), 'an HMAC of the id under the same salt without the label is no signature');
        self::assertNull($cookie->verify($id . '.' . hash_hmac('sha256', $component . ':' . $id, wp_salt('nonce'))));
    }

    #[Test]
    public function theExceptionsExtendTheAdapterException(): void
    {
        self::assertSame(WordPressAdapterException::class, get_parent_class(WpSessionPayloadException::class));
        self::assertInstanceOf(WpSessionPayloadException::class, WpSessionPayloadException::notEncodable('x'));
        self::assertSame('The session record is 9000 bytes, over the limit of 8192; keep large data in a table of the product and a key in the session.', WpSessionPayloadException::tooLarge(9000, 8192)->getMessage());
    }
}
