<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Session;

use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Runtime\WpComponentContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The `wp_logout` step of the session storage (WP-013; WP-008, rule 24): it
 * deletes the row of the session the token names and reads nothing else of
 * the request.
 *
 * @internal
 */
#[CoversClass(WpSessionStorage::class)]
final class WpSessionStorageTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_metadata'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_metadata']);
        $_COOKIE = [];
        $_GET = [];
        $_POST = [];
        unset($_SERVER['HTTP_COOKIE']);
    }

    #[Test]
    public function destroyLoggedInReadsOnlyTheSessionToken(): void
    {
        $own = WpSessionStorage::metaKey('session-unit', 'token-a');
        $other = WpSessionStorage::metaKey('session-unit', 'token-b');
        $GLOBALS['__wp_test_metadata']['user'][7] = [$own => 'row-a', $other => 'row-b'];
        $GLOBALS['__wp_test_metadata']['user'][8] = [$own => 'row-a-of-8'];

        // The request names another session everywhere a read could look.
        $_COOKIE = ['wordpress_logged_in_x' => 'admin|1|token-b|h', 'middag_session' => 'token-b'];
        $_GET = ['token' => 'token-b'];
        $_POST = ['token' => 'token-b'];
        $_SERVER['HTTP_COOKIE'] = 'wordpress_logged_in_x=admin|1|token-b|h';
        $stack = new RequestStack();
        $stack->push(Request::create('/wp-login.php?action=logout&token=token-b', 'GET', [], $_COOKIE));

        $storage = $this->storage($stack);
        $storage->destroyLoggedIn(7, 'token-a');

        self::assertSame([$other => 'row-b'], $GLOBALS['__wp_test_metadata']['user'][7], 'only the row of the given token is deleted');
        self::assertSame([$own => 'row-a-of-8'], $GLOBALS['__wp_test_metadata']['user'][8], 'only the given user is touched');

        // No user or no token: nothing is deleted.
        $empty = WpSessionStorage::metaKey('session-unit', '');
        $GLOBALS['__wp_test_metadata']['user'][0] = [$other => 'row-b-of-0'];
        $GLOBALS['__wp_test_metadata']['user'][7][$empty] = 'row-empty';
        $storage->destroyLoggedIn(0, 'token-b');
        $storage->destroyLoggedIn(7, '');
        self::assertSame([$other => 'row-b-of-0'], $GLOBALS['__wp_test_metadata']['user'][0]);
        self::assertSame([$other => 'row-b', $empty => 'row-empty'], $GLOBALS['__wp_test_metadata']['user'][7]);
    }

    private function storage(RequestStack $stack): WpSessionStorage
    {
        return new WpSessionStorage(
            new WpComponentContext('session-unit', '1.0.0'),
            $stack,
            new WpAuthenticator(new NullLogger()),
            sapi: 'fpm-fcgi',
            headersSent: static fn (): bool => false,
            sendHeader: static function (string $line): void {},
        );
    }
}
