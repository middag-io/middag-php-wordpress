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

use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Http\RecordingEmitter;
use Middag\WordPress\Tests\Http\TerminateSignal;
use Middag\WordPress\Tests\Integration\Http\Fixture\Front\PagesController;
use Middag\WordPress\Tests\Integration\Http\Fixture\FrontFixtureKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WP;
use WP_User;

/**
 * WP-008 rules 20 to 22 on a real WordPress: `WP::parse_request()` matches
 * the plugin's rewrite rules, and the front entry serves a route only when
 * that rule matched. A public query variable that names a route, which
 * WordPress reads from `$_GET` and `$_POST` into `query_vars`, selects
 * nothing; the rules are stored by one flush and the fingerprint keeps them.
 *
 * @internal
 */
#[CoversClass(PublicRouteRegistrar::class)]
final class PublicRouteIntegrationTest extends TestCase
{
    private static int $viewer = 0;

    private static mixed $permalinks = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        WpKernel::resetAll();

        self::$permalinks = get_option('permalink_structure');
        update_option('permalink_structure', '/%postname%/');
        $GLOBALS['wp_rewrite']->init();
        delete_option(FrontFixtureKernel::COMPONENT . '_rewrite_fingerprint');

        $id = wp_insert_user([
            'user_login' => 'front_it_viewer',
            'user_pass' => wp_generate_password(),
            'user_email' => 'viewer@front-it.example.org',
            'role' => 'subscriber',
        ]);
        self::assertIsInt($id);
        self::$viewer = $id;
        $user = get_user_by('id', $id);
        self::assertInstanceOf(WP_User::class, $user);
        $user->add_cap(FrontFixtureKernel::CAPABILITIES['orders.view']);

        FrontFixtureKernel::init();
        $public = FrontFixtureKernel::get(PublicRouteRegistrar::class);
        self::assertInstanceOf(PublicRouteRegistrar::class, $public);
        FrontFixtureKernel::addRoutes($public);
        $public->register();
    }

    public static function tearDownAfterClass(): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user(self::$viewer);
        WpKernel::resetAll();
        remove_all_filters('query_vars');
        update_option('permalink_structure', self::$permalinks);
        $GLOBALS['wp_rewrite']->init();
        flush_rewrite_rules(false);
        delete_option(FrontFixtureKernel::COMPONENT . '_rewrite_fingerprint');
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        PagesController::$ran = [];
        wp_set_current_user(0);
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        $_GET = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/';
        unset($_SERVER['HTTP_ACCEPT']);
    }

    #[Test]
    public function theRulesAreStoredByOneFlush(): void
    {
        $rules = get_option('rewrite_rules');
        self::assertIsArray($rules);
        self::assertSame('index.php?front_it_route=order', $rules['^front\-it/orders/(?:\d+)/?$'] ?? null);
        self::assertSame('index.php?front_it_route=welcome', $rules['^front\-it/welcome/?$'] ?? null);
        self::assertIsString(get_option(FrontFixtureKernel::COMPONENT . '_rewrite_fingerprint'));
    }

    #[Test]
    public function dispatchServesTheRouteWordPressMatched(): void
    {
        wp_set_current_user(self::$viewer);

        $wp = $this->parse('GET', '/front-it/orders/42?id=7&front_it_route=welcome');
        self::assertSame('^front\-it/orders/(?:\d+)/?$', $wp->matched_rule);

        self::assertSame([200, 'order 42'], $this->dispatch());
        self::assertSame(['order:42'], PagesController::$ran);
    }

    #[Test]
    public function dispatchRequiresTheMatchedRuleAndTheExactQueryVarKey(): void
    {
        wp_set_current_user(self::$viewer);

        // The rule of the welcome page matched; nothing names the order.
        $wp = $this->parse('GET', '/front-it/welcome/');
        self::assertSame('front_it_route=welcome', $wp->matched_query);
        self::assertSame([200, 'welcome'], $this->dispatch());

        // A path no rule of the plugin takes: WordPress matched another rule.
        $wp = $this->parse('GET', '/front-it/orders/abc');
        self::assertNotSame('^front\-it/orders/(?:\d+)/?$', $wp->matched_rule);
        self::assertNull($this->dispatch());

        // Another plugin's rule whose target names this plugin's route: the
        // query names the route, but the rule WordPress matched is not its own.
        add_rewrite_rule('^front-it-other/([0-9]+)/?$', 'index.php?front_it_route=order', 'top');
        flush_rewrite_rules(false);

        try {
            $wp = $this->parse('GET', '/front-it-other/42');
            self::assertSame('^front-it-other/([0-9]+)/?$', $wp->matched_rule);
            self::assertSame('front_it_route=order', $wp->matched_query);
            self::assertNull($this->dispatch());
        } finally {
            unset($GLOBALS['wp_rewrite']->extra_rules_top['^front-it-other/([0-9]+)/?$']);
            flush_rewrite_rules(false);
        }

        self::assertSame(['welcome'], PagesController::$ran);
    }

    #[Test]
    public function aQueryVarCannotForceARoute(): void
    {
        wp_set_current_user(self::$viewer);

        // WordPress reads the public variable from the query and the body
        // into query_vars, but no rule of the plugin matched.
        $wp = $this->parse('GET', '/?front_it_route=order&id=42');
        self::assertSame('order', $wp->query_vars['front_it_route'] ?? null);
        self::assertNull($this->dispatch());

        $_POST = ['front_it_route' => 'order'];
        $wp = $this->parse('POST', '/sample-page/');
        self::assertSame('order', $wp->query_vars['front_it_route'] ?? null);
        self::assertNull($this->dispatch());

        self::assertSame([], PagesController::$ran);
    }

    #[Test]
    public function anAnonymousCallerOfACapabilityRouteGets401(): void
    {
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $this->parse('GET', '/front-it/orders/42');

        $answer = $this->dispatch();
        self::assertIsArray($answer);
        self::assertSame(401, $answer[0]);
        self::assertSame([], PagesController::$ran);
    }

    /**
     * Let the real WordPress parse a request, as `wp()` does.
     */
    private function parse(string $method, string $uri): WP
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $uri;
        $query = parse_url($uri, PHP_URL_QUERY);
        $_GET = [];

        if (\is_string($query)) {
            parse_str($query, $_GET);
        }

        $wp = new WP();
        $wp->parse_request();
        $GLOBALS['wp'] = $wp;

        return $wp;
    }

    /**
     * Run the front entry on a new registrar state: the status and body it
     * emitted, or null when it let WordPress answer.
     *
     * @return null|array{0: null|int, 1: string}
     */
    private function dispatch(): ?array
    {
        $public = FrontFixtureKernel::get(PublicRouteRegistrar::class);
        self::assertInstanceOf(PublicRouteRegistrar::class, $public);
        $emitter = FrontFixtureKernel::get(FrontFixtureKernel::EMITTER_ID);
        self::assertInstanceOf(RecordingEmitter::class, $emitter);
        $emitter->status = null;
        $emitter->body = '';
        $emitter->headers = [];

        // The entry answers one request per process: a new one per call.
        (fn (): false => $this->handled = false)->call($public);

        try {
            $emitter->capture(static function () use ($public): void {
                $public->dispatch();
            });
        } catch (TerminateSignal) {
            return [$emitter->status, $emitter->body];
        }

        return null;
    }
}
