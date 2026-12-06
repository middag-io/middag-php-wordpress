<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Admin;

use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Http\RecordingEmitter;
use Middag\WordPress\Tests\Http\TerminateSignal;
use Middag\WordPress\Tests\Runtime\Fixture\Admin\PageFallback;
use Middag\WordPress\Tests\Runtime\Fixture\Admin\ThingsController;
use Middag\WordPress\Tests\Runtime\Fixture\AdminKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

require_once __DIR__ . '/../stubs/wp-request-stubs.php';

/**
 * Drives the admin entry of a booted product end to end: the real compiled
 * container of {@see AdminKernel}, its `http_kernel`, its access gate over the
 * WordPress ports, and the hooks its `wire()` adds. Only the registrar's
 * emitter is a recording double, so the status, headers and body that leave
 * on `admin_init` and in the shell are assertable and the end of the request
 * is a {@see TerminateSignal}.
 *
 * @internal
 */
abstract class AdminEntryTestCase extends TestCase
{
    protected const string EMITTER_ID = 'test.admin_emitter';

    /** Whether the last admin_init ended the request. */
    protected bool $ended = false;

    protected function setUp(): void
    {
        WpKernel::resetAll();
        ThingsController::$ran = [];
        PageFallback::$calls = [];
        AdminKernel::$change = static function (ContainerBuilder $builder): void {
            self::useRecordingEmitter($builder);
        };

        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['__wp_test_admin_menus'] = [];
        $GLOBALS['__wp_test_admin_submenus'] = [];
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
        $GLOBALS['__wp_test_logged_in'] = true;
        $GLOBALS['__wp_test_user_id'] = 7;
        $GLOBALS['__wp_test_caps'] = [];
        $this->ended = false;
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        AdminKernel::$change = null;
        unset(
            $GLOBALS['__wp_test_actions'],
            $GLOBALS['__wp_test_admin_menus'],
            $GLOBALS['__wp_test_admin_submenus'],
            $GLOBALS['__wp_test_did_action'],
            $GLOBALS['__wp_test_options'],
            $GLOBALS['__wp_test_logged_in'],
            $GLOBALS['__wp_test_user_id'],
            $GLOBALS['__wp_test_caps'],
            $GLOBALS['__wp_test_current_action'],
            $GLOBALS['pagenow'],
        );
        $_GET = [];
        $_POST = [];
        unset($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], $_SERVER['SCRIPT_NAME'], $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_X_WP_NONCE'], $_SERVER['HTTP_X_INERTIA'], $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'], $_SERVER['HTTP_ACCEPT']);
    }

    /**
     * Route the registrar's emitter to a public recording double.
     */
    protected static function useRecordingEmitter(ContainerBuilder $builder): void
    {
        $builder->register(self::EMITTER_ID, RecordingEmitter::class)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        $builder->getDefinition(AdminRouteRegistrar::class)->replaceArgument(7, new Reference(self::EMITTER_ID));
    }

    /**
     * Grant the current user the mapped capabilities of these domain keys.
     */
    protected function grant(string ...$keys): void
    {
        foreach ($keys as $key) {
            $GLOBALS['__wp_test_caps'][AdminKernel::CAPABILITIES[$key]] = true;
        }
    }

    /**
     * Boot the product and fire `admin_menu`, as `wp-admin/menu.php` does
     * before `admin_init`.
     */
    protected function boot(): void
    {
        AdminKernel::init();
        $GLOBALS['__wp_test_current_action'] = 'admin_menu';
        do_action('admin_menu');
    }

    /**
     * A new request: a fresh boot of the product, as WordPress boots it once
     * per request.
     */
    protected function reboot(): void
    {
        WpKernel::resetAll();
        ThingsController::$ran = [];
        PageFallback::$calls = [];
        $GLOBALS['__wp_test_actions'] = [];
        $this->ended = false;
        $this->boot();
    }

    /**
     * Set the superglobals of one admin request.
     *
     * @param array<string, string> $query
     * @param array<string, string> $post
     * @param array<string, string> $server
     */
    protected function request(string $script, array $query, string $method = 'GET', array $post = [], array $server = []): void
    {
        $GLOBALS['pagenow'] = $script;
        $_GET = $query;
        $_POST = $post;
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['SCRIPT_NAME'] = '/wp-admin/' . $script;
        $_SERVER['REQUEST_URI'] = '/wp-admin/' . $script . ($query === [] ? '' : '?' . http_build_query($query));

        foreach ($server as $key => $value) {
            $_SERVER[$key] = $value;
        }
    }

    /**
     * Fire `admin_init`, as `wp-admin/admin.php`, `admin-post.php` and
     * `admin-ajax.php` do; records whether the entry ended the request.
     */
    protected function adminInit(): void
    {
        $GLOBALS['__wp_test_current_action'] = 'admin_init';

        try {
            do_action('admin_init');
        } catch (TerminateSignal) {
            $this->ended = true;
        }
    }

    /**
     * The menu page callback WordPress runs inside the admin shell.
     */
    protected function renderPage(): void
    {
        $this->registrar()->renderApp();
    }

    protected function registrar(): AdminRouteRegistrar
    {
        $registrar = AdminKernel::get(AdminRouteRegistrar::class);
        self::assertInstanceOf(AdminRouteRegistrar::class, $registrar);

        return $registrar;
    }

    protected function emitter(): RecordingEmitter
    {
        $emitter = AdminKernel::get(self::EMITTER_ID);
        self::assertInstanceOf(RecordingEmitter::class, $emitter);

        return $emitter;
    }

    /**
     * The nonce of the product's default CSRF token id (WP-004, rule 3).
     */
    protected function nonce(): string
    {
        return wp_create_nonce('admin-fixture:middag');
    }
}
