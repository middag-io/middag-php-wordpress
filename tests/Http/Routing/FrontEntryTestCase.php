<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Routing;

use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Http\RecordingEmitter;
use Middag\WordPress\Tests\Http\TerminateSignal;
use Middag\WordPress\Tests\Runtime\Fixture\Front\OrdersController;
use Middag\WordPress\Tests\Runtime\Fixture\FrontKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use WP;

require_once __DIR__ . '/../../stubs/wp-request-stubs.php';

require_once __DIR__ . '/../../stubs/wp-schema-stubs.php';

/**
 * Drives the front entry of a booted plugin end to end: the real compiled
 * container of {@see FrontKernel}, its `http_kernel` and access gate over the
 * WordPress ports, and the hooks its `wire()` adds. The registrar's emitter
 * is a recording double. WordPress's rule matching is played by
 * {@see parse()}, which matches the recorded rewrite rules in order as
 * `WP::parse_request()` does and leaves `$wp` as WordPress leaves it; the
 * integration suite proves the same on a real WordPress.
 *
 * @internal
 */
abstract class FrontEntryTestCase extends TestCase
{
    protected const string EMITTER_ID = 'test.front_emitter';

    protected const string ADMIN_EMITTER_ID = 'test.front_admin_emitter';

    /** Whether the last template_redirect ended the request. */
    protected bool $ended = false;

    protected function setUp(): void
    {
        WpKernel::resetAll();
        OrdersController::$ran = [];
        FrontKernel::$routes = null;
        FrontKernel::$change = static function (ContainerBuilder $builder): void {
            $builder->register(self::EMITTER_ID, RecordingEmitter::class)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
            $builder->getDefinition(PublicRouteRegistrar::class)->replaceArgument(5, new Reference(self::EMITTER_ID));
            $builder->register(self::ADMIN_EMITTER_ID, RecordingEmitter::class)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
            $builder->getDefinition(AdminRouteRegistrar::class)->replaceArgument(8, new Reference(self::ADMIN_EMITTER_ID));
        };

        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['__wp_test_filters'] = [];
        $GLOBALS['__wp_test_rewrite_rules'] = [];
        $GLOBALS['__wp_test_flush_rewrite'] = [];
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
        $GLOBALS['__wp_test_logged_in'] = false;
        $GLOBALS['__wp_test_user_id'] = 0;
        $GLOBALS['__wp_test_caps'] = [];
        $this->ended = false;
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        FrontKernel::$change = null;
        FrontKernel::$routes = null;
        unset(
            $GLOBALS['__wp_test_actions'],
            $GLOBALS['__wp_test_filters'],
            $GLOBALS['__wp_test_rewrite_rules'],
            $GLOBALS['__wp_test_flush_rewrite'],
            $GLOBALS['__wp_test_did_action'],
            $GLOBALS['__wp_test_options'],
            $GLOBALS['__wp_test_logged_in'],
            $GLOBALS['__wp_test_user_id'],
            $GLOBALS['__wp_test_caps'],
            $GLOBALS['__wp_test_current_action'],
            $GLOBALS['__wp_test_query_vars'],
            $GLOBALS['wp'],
        );
        $_GET = [];
        $_POST = [];
        unset($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], $_SERVER['SCRIPT_NAME'], $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_ACCEPT'], $_SERVER['HTTP_X_WP_NONCE']);
    }

    /**
     * Forget the booted plugin and the hooks and rules it added, as a new
     * request does.
     */
    protected function resetPlugin(): void
    {
        WpKernel::resetAll();
        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['__wp_test_filters'] = [];
        $GLOBALS['__wp_test_rewrite_rules'] = [];
        $this->ended = false;
    }

    /**
     * Boot the plugin and fire `init`, which adds and registers its routes.
     */
    protected function boot(): void
    {
        FrontKernel::init();
        $GLOBALS['__wp_test_current_action'] = 'init';
        do_action('init');
    }

    protected function registrar(): PublicRouteRegistrar
    {
        $registrar = FrontKernel::get(PublicRouteRegistrar::class);
        self::assertInstanceOf(PublicRouteRegistrar::class, $registrar);

        return $registrar;
    }

    protected function emitter(): RecordingEmitter
    {
        $emitter = FrontKernel::get(self::EMITTER_ID);
        self::assertInstanceOf(RecordingEmitter::class, $emitter);

        return $emitter;
    }

    /**
     * Set the superglobals of one front request and let WordPress match it.
     *
     * @param array<string, string> $query
     * @param array<string, string> $post
     * @param array<string, string> $server
     */
    protected function request(string $path, string $method = 'GET', array $query = [], array $post = [], array $server = []): void
    {
        $_GET = $query;
        $_POST = $post;
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_SERVER['REQUEST_URI'] = $path . ($query === [] ? '' : '?' . http_build_query($query));

        foreach ($server as $key => $value) {
            $_SERVER[$key] = $value;
        }

        $this->parse($path, $query, $post);
    }

    /**
     * What `WP::parse_request()` leaves for a request: the first recorded
     * rule that matches the path without its slashes (raw or decoded) sets
     * `matched_rule` and `matched_query`; the public query variables are read
     * from `$_POST`, then `$_GET`, then the rule's query, as
     * `wp-includes/class-wp.php` reads them.
     *
     * @param array<string, string> $query
     * @param array<string, string> $post
     */
    protected function parse(string $path, array $query = [], array $post = []): void
    {
        $wp = new WP();
        $wp->request = trim($path, '/');

        $ruleVars = [];

        foreach ($GLOBALS['__wp_test_rewrite_rules'] ?? [] as $rule) {
            if (preg_match('#^' . $rule['regex'] . '#', $wp->request) === 1 || preg_match('#^' . $rule['regex'] . '#', urldecode($wp->request)) === 1) {
                $wp->matched_rule = $rule['regex'];
                $wp->matched_query = (string) preg_replace('!^.+\?!', '', $rule['query']);
                parse_str($wp->matched_query, $ruleVars);

                break;
            }
        }

        $GLOBALS['wp'] = $wp;
        $GLOBALS['__wp_test_query_vars'] = [...$ruleVars, ...$query, ...$post];
    }

    /**
     * Fire `template_redirect`; records whether the entry ended the request.
     */
    protected function templateRedirect(): void
    {
        $GLOBALS['__wp_test_current_action'] = 'template_redirect';

        try {
            do_action('template_redirect');
        } catch (TerminateSignal) {
            $this->ended = true;
        }
    }

    /**
     * Log a user in with the mapped capabilities of these keys.
     */
    protected function logIn(string ...$keys): void
    {
        $GLOBALS['__wp_test_logged_in'] = true;
        $GLOBALS['__wp_test_user_id'] = 7;

        foreach ($keys as $key) {
            $GLOBALS['__wp_test_caps'][FrontKernel::CAPABILITIES[$key]] = true;
        }
    }

    /**
     * The nonce of the plugin's default CSRF token id on a page (WP-004, rule 3).
     */
    protected function nonce(): string
    {
        return wp_create_nonce(FrontKernel::COMPONENT . ':front_fixture');
    }
}
