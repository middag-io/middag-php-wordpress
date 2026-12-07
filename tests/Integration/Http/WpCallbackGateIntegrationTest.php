<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http;

use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Security\WpCallbackGate;
use Middag\WordPress\Security\WpNonceVerifier;
use Middag\WordPress\Tests\Integration\Http\Fixture\FrontFixtureKernel;
use Middag\WordPress\Tests\Security\Fixture\CallbackActions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WP_User;

/**
 * WP-008 rule 25 on a real WordPress: an `admin_post_*` handler gated by
 * `WpCallbackGate` does nothing for a forged GET, and a GET action link
 * built with `WpNonceVerifier::actionUrl()` carries the nonce WordPress
 * verifies for the logged-in user; `wp_die()` ends the refusal with its
 * status, through a handler that throws instead of exiting, and a handler
 * that returns still leaves the refused body unrun.
 *
 * @internal
 */
#[CoversClass(WpCallbackGate::class)]
final class WpCallbackGateIntegrationTest extends TestCase
{
    private static int $viewer = 0;

    /** @var list<string> */
    private array $ran = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        WpKernel::resetAll();

        $id = wp_insert_user([
            'user_login' => 'callback_it_viewer',
            'user_pass' => wp_generate_password(),
            'user_email' => 'viewer@callback-it.example.org',
            'role' => 'subscriber',
        ]);
        self::assertIsInt($id);
        self::$viewer = $id;
        $user = get_user_by('id', $id);
        self::assertInstanceOf(WP_User::class, $user);
        $user->add_cap(FrontFixtureKernel::CAPABILITIES['orders.view']);

        FrontFixtureKernel::init();
    }

    public static function tearDownAfterClass(): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user(self::$viewer);
        WpKernel::resetAll();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $this->ran = [];
        wp_set_current_user(self::$viewer);
        add_filter('wp_die_handler', [$this, 'dieHandler']);
        add_action('admin_post_callback_it_approve', [$this, 'approve']);
        add_action('admin_post_callback_it_link', [$this, 'approveLink']);
    }

    protected function tearDown(): void
    {
        remove_filter('wp_die_handler', [$this, 'dieHandler']);
        remove_all_actions('admin_post_callback_it_approve');
        remove_all_actions('admin_post_callback_it_link');
        wp_set_current_user(0);
        $_GET = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/';
        unset($_SERVER['HTTP_ORIGIN']);
    }

    /**
     * @return callable(string, string, array<string, mixed>): never
     */
    public function dieHandler(): callable
    {
        return static function (mixed $message, mixed $title = '', mixed $args = []): never {
            $status = \is_array($args) ? ($args['response'] ?? 0) : 0;

            throw new RuntimeException('wp_die', \is_int($status) ? $status : 0);
        };
    }

    public function approve(): void
    {
        $this->gate()->enforce(CallbackActions::class, 'approve', WpSurface::Admin, ['POST']);
        $this->ran[] = 'approve';
    }

    public function approveLink(): void
    {
        $this->gate()->enforce(CallbackActions::class, 'approveLink', WpSurface::Admin, ['GET'], nonceOnSafeMethod: true);
        $this->ran[] = 'link';
    }

    #[Test]
    public function aForgedGetToAnAdminPostHandlerDoesNothing(): void
    {
        $nonce = wp_create_nonce(FrontFixtureKernel::COMPONENT . ':front_it');

        self::assertSame(405, $this->fire('admin_post_callback_it_approve', 'GET', ['_wpnonce' => $nonce]));
        self::assertSame(403, $this->fire('admin_post_callback_it_approve', 'POST', [], ['_wpnonce' => 'forged']));
        self::assertSame([], $this->ran);

        wp_set_current_user(0);
        self::assertSame(401, $this->fire('admin_post_callback_it_approve', 'POST', [], ['_wpnonce' => $nonce]));
        wp_set_current_user(self::$viewer);

        self::assertNull($this->fire('admin_post_callback_it_approve', 'POST', [], ['_wpnonce' => $nonce]));
        self::assertSame(['approve'], $this->ran);
    }

    #[Test]
    public function aGetActionLinkNeedsItsNonce(): void
    {
        $verifier = (fn (): WpNonceVerifier => $this->nonces)->call($this->gate());
        $link = $verifier->actionUrl(admin_url('admin-post.php?action=callback_it_link'), 'approve-link');
        // wp_nonce_url() escapes the URL for an href attribute.
        self::assertStringContainsString('&amp;_wpnonce=', $link);
        parse_str((string) parse_url(html_entity_decode($link), PHP_URL_QUERY), $query);
        self::assertIsString($query['_wpnonce'] ?? null);

        self::assertSame(403, $this->fire('admin_post_callback_it_link', 'GET', ['action' => 'callback_it_link']));
        self::assertSame(403, $this->fire('admin_post_callback_it_link', 'GET', ['action' => 'callback_it_link', '_wpnonce' => wp_create_nonce(FrontFixtureKernel::COMPONENT . ':front_it')]));
        self::assertSame([], $this->ran);

        self::assertNull($this->fire('admin_post_callback_it_link', 'GET', $query));
        self::assertSame(['link'], $this->ran);

        // The link of one user is no link for another.
        wp_set_current_user(1);
        self::assertSame(403, $this->fire('admin_post_callback_it_link', 'GET', $query));
    }

    #[Test]
    public function aRefusalEndsTheRequestWhenTheDieHandlerReturns(): void
    {
        // wp_die() ends the request only through its handler; a handler of
        // another plugin may return, and the refused body must still not run.
        foreach (['GET' => "wp_die 405\n", 'POST' => "wp_die 401\n"] as $method => $expected) {
            $process = proc_open([PHP_BINARY, __DIR__ . '/Fixture/callback-refusal.php', $method], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $output = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            proc_close($process);

            self::assertSame($expected, $output, $method . ' ' . $errors);
        }
    }

    private function gate(): WpCallbackGate
    {
        $gate = FrontFixtureKernel::get(WpCallbackGate::class);
        self::assertInstanceOf(WpCallbackGate::class, $gate);

        return $gate;
    }

    /**
     * Fire a handler as `admin-post.php` does: the status of `wp_die()`, or
     * null when the handler returned.
     *
     * @param array<string, mixed>  $query
     * @param array<string, string> $post
     */
    private function fire(string $hook, string $method, array $query = [], array $post = []): ?int
    {
        $_GET = $query;
        $_POST = $post;
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = '/wp-admin/admin-post.php' . ($query === [] ? '' : '?' . http_build_query($query));
        $_SERVER['HTTP_ORIGIN'] = 'http://localhost';

        try {
            do_action($hook);
        } catch (RuntimeException $runtimeException) {
            return $runtimeException->getCode();
        }

        return null;
    }
}
