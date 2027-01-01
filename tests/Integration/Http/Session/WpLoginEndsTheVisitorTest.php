<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Session;

use Closure;
use Middag\WordPress\Exception\WordPressDatabaseException;
use Middag\WordPress\Http\Session\WpSessionHooks;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Tests\Integration\Cache\HoldsTheRowsOfAGroup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use WP_User;

/**
 * A login deletes the record of the visitor (WP-013): another process, with a
 * copy of the cookie of before, finds nothing.
 *
 * @internal
 */
final class WpLoginEndsTheVisitorTest extends SessionTestCase
{
    use HoldsTheRowsOfAGroup;

    private const string OTHER = 'session-other';

    private const array ACTIONS = ['wp_login', 'set_logged_in_cookie', 'wp_logout'];

    /** @var array<string, mixed> */
    private array $hooks = [];

    /** @var array<string, mixed> */
    private array $browser = [];

    /** @var list<array{string, array<string, mixed>}> */
    private array $log = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->browser = $_COOKIE;

        foreach (self::ACTIONS as $action) {
            $this->hooks[$action] = isset($GLOBALS['wp_filter'][$action]) ? clone $GLOBALS['wp_filter'][$action] : null;
            remove_all_actions($action);
        }

        add_filter('send_auth_cookies', '__return_false');
    }

    protected function tearDown(): void
    {
        $this->letTheRowsGo();
        remove_filter('send_auth_cookies', '__return_false');

        foreach ($this->hooks as $action => $hook) {
            remove_all_actions($action);

            if ($hook !== null) {
                $GLOBALS['wp_filter'][$action] = $hook;
            }
        }

        $_COOKIE = $this->browser;
        parent::tearDown();
    }

    /**
     * @param list<string> $actions
     */
    #[Test]
    #[DataProvider('logins')]
    public function theCookieOfBeforeReadsNothing(array $actions, bool $headersSent): void
    {
        $cookies = $this->aVisitorWith(['note' => 'old']);
        $bystander = $this->aVisitorWith(['note' => 'of another visitor']);
        self::assertSame(['note' => 'old'], SessionReadByAnotherProcess::read(self::COMPONENT, $cookies));

        // No request of the plugin is on the stack, as in wp-login.php.
        $this->leave();
        $_COOKIE = $cookies;
        $this->headersSent = $headersSent;
        $this->register($this->logged());

        foreach ($actions as $action) {
            $this->fire($action);
        }

        self::assertSame([], SessionReadByAnotherProcess::read(self::COMPONENT, $cookies));
        self::assertSame(['note' => 'of another visitor'], SessionReadByAnotherProcess::read(self::COMPONENT, $bystander));
        self::assertSame([], $this->rowsOf($cookies), 'the lifetime goes too');
        self::assertCount($headersSent ? 0 : \count($actions), $this->sent);
        self::assertSame([], $this->log);
    }

    /**
     * @return iterable<string, array{list<string>, bool}>
     */
    public static function logins(): iterable
    {
        foreach (['before' => false, 'after' => true] as $when => $sent) {
            yield "wp_login, {$when} the headers" => [['wp_login'], $sent];

            yield "set_logged_in_cookie, {$when} the headers" => [['set_logged_in_cookie'], $sent];

            yield "both, {$when} the headers" => [['set_logged_in_cookie', 'wp_login'], $sent];
        }
    }

    #[Test]
    public function aRealLoginByPasswordDeletesItAndCarriesNothing(): void
    {
        $cookies = $this->aVisitorWith(['note' => 'old']);
        $_COOKIE = $cookies;
        $this->visit($cookies);
        $storage = $this->logged();
        $session = $this->session($storage);
        self::assertSame('old', $session->get('note'));
        $session->set('note', 'changed before the login');
        $this->register($storage);
        wp_set_password('a password', self::$users['alice']);

        $person = wp_signon(['user_login' => $this->user()->user_login, 'user_password' => 'a password'], false);

        self::assertInstanceOf(WP_User::class, $person);
        self::assertCount(2, $this->sent, 'WordPress runs both hooks in this login');
        $storage->save();
        self::assertSame([], SessionReadByAnotherProcess::read(self::COMPONENT, $cookies));
        self::assertSame([], $this->rowsOf($cookies));

        $this->visit($cookies);
        $token = $this->signIn('alice');
        self::assertNull($session->get('note'), 'nothing crosses into the login');
        $session->set('after', 'yes');
        $storage->save();
        self::assertSame(['after' => 'yes'], $this->loggedInRecord('alice', $token)['data'][WpSessionStorage::bagKey(self::COMPONENT, 'attributes')] ?? null);
        self::assertSame([], $this->log);
    }

    #[Test]
    public function aVisitorWhoseCookieThisProcessGaveIsDeletedToo(): void
    {
        $this->visit();
        $storage = $this->logged();
        $session = $this->session($storage);
        $session->set('note', 'old');
        $storage->save();
        $cookies = [$this->cookieName() => (string) $storage->pendingCookie()?->getValue()];
        self::assertSame(['note' => 'old'], SessionReadByAnotherProcess::read(self::COMPONENT, $cookies));
        $this->visit();
        $this->register($storage);
        $this->fire('wp_login');

        self::assertSame([], SessionReadByAnotherProcess::read(self::COMPONENT, $cookies));
    }

    /**
     * Code that logs a person in may not say to WordPress who it is in this request.
     */
    #[Test]
    public function whatIsWrittenAfterTheLoginNeverGoesToTheRecordOfBefore(): void
    {
        $cookies = $this->aVisitorWith(['note' => 'old']);
        $_COOKIE = $cookies;
        $this->visit($cookies);
        $storage = $this->logged();
        $session = $this->session($storage);
        $this->register($storage);
        $this->fire('set_logged_in_cookie');

        self::assertNull($session->get('note'));
        $session->set('note', 'after');
        $storage->save();
        self::assertSame([], SessionReadByAnotherProcess::read(self::COMPONENT, $cookies));
        self::assertNotSame($cookies[$this->cookieName()], $storage->pendingCookie()?->getValue());
    }

    #[Test]
    public function aCookieThatTheLibraryDidNotSignEndsNothing(): void
    {
        $cookies = $this->aVisitorWith(['note' => 'old']);
        $value = $cookies[$this->cookieName()];
        $id = $this->idOf($value);
        $ofTheOther = $this->aVisitorWith(['note' => 'old'], self::OTHER)[$this->cookieName(self::OTHER)];
        $this->leave();
        $statements = 0;
        $count = static function (string $sql) use (&$statements): string {
            $statements += str_contains($sql, 'middaglib') ? 1 : 0;

            return $sql;
        };
        add_filter('query', $count);

        foreach ([$id, $id . '.' . str_repeat('0', 64), substr($value, 0, -1) . (str_ends_with($value, '0') ? '1' : '0'), $value . "\n", $ofTheOther, '', [$value]] as $sent) {
            $_COOKIE = [$this->cookieName() => $sent];
            remove_all_actions('wp_login');
            $this->register($this->logged());
            $this->fire('wp_login');
        }

        remove_filter('query', $count);
        self::assertSame(0, $statements);
        self::assertSame([], $this->log);
        self::assertSame(['note' => 'old'], SessionReadByAnotherProcess::read(self::COMPONENT, $cookies));
    }

    #[Test]
    public function eachPluginDeletesItsOwnOnly(): void
    {
        $cookies = $this->aVisitorWith(['note' => 'one']) + $this->aVisitorWith(['note' => 'two'], self::OTHER);
        $this->leave();
        $_COOKIE = $cookies;
        $this->register($this->logged());
        $this->fire('wp_login');
        self::assertSame([], SessionReadByAnotherProcess::read(self::COMPONENT, $cookies));
        self::assertSame(['note' => 'two'], SessionReadByAnotherProcess::read(self::OTHER, $cookies));

        $this->register($this->logged(self::OTHER));
        $this->fire('wp_login');
        self::assertSame([], SessionReadByAnotherProcess::read(self::OTHER, $cookies));
        self::assertSame([], $this->log);
    }

    #[Test]
    public function aRecordThatTheDatabaseKeptIsInTheLogAndTheLoginGoesOn(): void
    {
        $cookies = $this->aVisitorWith(['note' => 'old']);
        $this->leave();
        $_COOKIE = $cookies;
        $this->register($this->logged());
        $this->holdTheRowsOf(WpSessionStorage::TRANSIENT_PREFIX . WpSessionStorage::componentHash(self::COMPONENT));

        $this->fire('set_logged_in_cookie');
        $this->fire('wp_login');

        self::assertCount(1, $this->log, 'the second hook does not wait for the row again');
        self::assertSame('The session of a visitor was not deleted.', $this->log[0][0]);
        self::assertInstanceOf(WordPressDatabaseException::class, $this->log[0][1]['exception'] ?? null);
        self::assertStringNotContainsString($this->idOf($cookies[$this->cookieName()]), $this->log[0][1]['exception']->getMessage());
        self::assertCount(2, $this->sent, 'the browser drops the cookie');

        // It was kept: the sweep and the lifetime of the record take it out.
        $this->letTheRowsGo();
        self::assertSame(['note' => 'old'], SessionReadByAnotherProcess::read(self::COMPONENT, $cookies));
    }

    #[Test]
    public function aRecordThatTheSessionCouldNotDeleteIsTriedAgainAtTheLogin(): void
    {
        $cookies = $this->aVisitorWith(['note' => 'old']);
        $_COOKIE = $cookies;
        $this->visit($cookies);
        $storage = $this->logged();
        $this->register($storage);
        $this->session($storage)->clear();
        $this->holdTheRowsOf(WpSessionStorage::TRANSIENT_PREFIX . WpSessionStorage::componentHash(self::COMPONENT));
        $storage->save();
        self::assertCount(1, $this->log);
        $this->letTheRowsGo();

        $this->fire('wp_login');

        self::assertCount(1, $this->log);
        self::assertSame([], SessionReadByAnotherProcess::read(self::COMPONENT, $cookies));
    }

    #[Test]
    public function aStoreThatThrowsDoesNotStopTheLogin(): void
    {
        $cookies = $this->aVisitorWith(['note' => 'old']);
        $this->leave();
        $_COOKIE = $cookies;
        $this->register($this->logged());
        $name = WpSessionStorage::transientName(self::COMPONENT, $this->idOf($cookies[$this->cookieName()]));
        $throw = static fn (): never => throw new RuntimeException('the store failed');
        add_action('delete_transient_' . $name, $throw);
        $this->fire('wp_login');
        remove_action('delete_transient_' . $name, $throw);

        self::assertSame('the store failed', ($this->log[0][1]['exception'] ?? null)?->getMessage());
        self::assertCount(1, $this->sent);
    }

    private function fire(string $action): void
    {
        $action === 'wp_login' ? do_action('wp_login', $this->user()->user_login, $this->user()) : wp_set_auth_cookie(self::$users['alice']);
    }

    private function user(): WP_User
    {
        $user = get_user_by('id', self::$users['alice']);
        self::assertInstanceOf(WP_User::class, $user);

        return $user;
    }

    private function register(WpSessionStorage $storage): void
    {
        (new WpSessionHooks(static fn (): WpSessionStorage => $storage))->register();
    }

    private function leave(): void
    {
        $this->visit();
        $this->stack->pop();
    }

    /**
     * @param array<string, string> $data
     *
     * @return array<string, string> the cookie of the visitor
     */
    private function aVisitorWith(array $data, string $component = self::COMPONENT): array
    {
        $this->visit();
        $storage = $this->storage($component);
        $session = $this->session($storage, $component);

        foreach ($data as $name => $value) {
            $session->set($name, $value);
        }

        $storage->save();

        return [$this->cookieName($component) => (string) $storage->pendingCookie()?->getValue()];
    }

    /**
     * @param array<string, string> $cookies
     *
     * @return list<string>
     */
    private function rowsOf(array $cookies): array
    {
        global $wpdb;

        return $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", '%' . $wpdb->esc_like(WpSessionStorage::transientName(self::COMPONENT, $this->idOf($cookies[$this->cookieName()])))));
    }

    private function logged(string $component = self::COMPONENT): WpSessionStorage
    {
        $keep = function (string $message, array $context): void {
            $this->log[] = [$message, $context];
        };

        return $this->storage($component, ['logger' => new class($keep) extends AbstractLogger {
            public function __construct(private readonly Closure $keep) {}

            public function log($level, string|Stringable $message, array $context = []): void
            {
                ($this->keep)((string) $message, $context);
            }
        }]);
    }
}
