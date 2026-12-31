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

use Closure;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Http\RecordingEmitter;
use Middag\WordPress\Tests\Http\TerminateSignal;
use Middag\WordPress\Tests\Runtime\Fixture\Admin\PageFallback;
use Middag\WordPress\Tests\Runtime\Fixture\Admin\ThingsController;
use Middag\WordPress\Tests\Runtime\Fixture\AdminKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

require_once __DIR__ . '/../stubs/wp-request-stubs.php';

/**
 * Drives the admin entry of a booted plugin end to end: the real compiled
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

    /** @var array{PHP_SELF?: mixed, SCRIPT_FILENAME?: mixed} the runner's own values, restored after the test */
    private array $runnerServer = [];

    protected function setUp(): void
    {
        $this->runnerServer = array_intersect_key($_SERVER, ['PHP_SELF' => true, 'SCRIPT_FILENAME' => true]);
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
        // admin_init runs in the admin: is_admin() is true for the whole request.
        $GLOBALS['__wp_test_is_admin'] = true;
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
            $GLOBALS['__wp_test_is_admin'],
            $GLOBALS['__wp_test_current_action'],
            $GLOBALS['pagenow'],
        );
        $_GET = [];
        $_POST = [];
        unset($_SERVER['PHP_SELF'], $_SERVER['SCRIPT_FILENAME']);
        $_SERVER = [...$_SERVER, ...$this->runnerServer];
        unset($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], $_SERVER['SCRIPT_NAME'], $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_X_WP_NONCE'], $_SERVER['HTTP_X_INERTIA'], $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'], $_SERVER['HTTP_ACCEPT'], $_SERVER['HTTP_X_PROBE'], $_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'], $_SERVER['HTTP_X_REQUESTED_WITH'], $_SERVER['CONTENT_TYPE']);
    }

    /**
     * Route the registrar's emitter to a public recording double.
     */
    protected static function useRecordingEmitter(ContainerBuilder $builder): void
    {
        RecordingEmitter::wire($builder, AdminRouteRegistrar::class, 9, 13, self::EMITTER_ID);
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
     * Boot the plugin and fire `admin_menu`, as `wp-admin/menu.php` does
     * before `admin_init`.
     */
    protected function boot(): void
    {
        AdminKernel::init();
        $GLOBALS['__wp_test_current_action'] = 'admin_menu';
        do_action('admin_menu');
    }

    /**
     * A new request: a fresh boot of the plugin, as WordPress boots it once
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
        // The server shape of a real request to the script, so the routed
        // request runs Symfony's own base URL and path resolution.
        $_SERVER['SCRIPT_NAME'] = '/wp-admin/' . $script;
        $_SERVER['PHP_SELF'] = '/wp-admin/' . $script;
        $_SERVER['SCRIPT_FILENAME'] = ABSPATH . 'wp-admin/' . $script;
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
            $this->emitter()->capture(static function (): void {
                do_action('admin_init');
            });
        } catch (TerminateSignal) {
            $this->ended = true;
        }
    }

    /**
     * The menu page callback WordPress runs inside the admin shell.
     */
    protected function renderPage(): void
    {
        $this->emitter()->capture(function (): void {
            $this->registrar()->renderApp();
        });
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
     * The nonce of the plugin's default CSRF token id (WP-004, rule 3).
     */
    protected function nonce(): string
    {
        return wp_create_nonce('admin-fixture:admin_fixture');
    }

    /**
     * The kernel's own answer to a plain GET of the path, outside the admin
     * entry: for a path no route takes, its RouterListener's 404.
     */
    protected function kernelAnswer(string $path = '/nowhere-at-all'): Response
    {
        $this->reboot();
        $kernel = AdminKernel::get(HttpKernelFactory::KERNEL_ID);
        self::assertInstanceOf(HttpKernelInterface::class, $kernel);

        return $kernel->handle(Request::create('https://example.test' . $path), HttpKernelInterface::MAIN_REQUEST);
    }

    /**
     * One admin request on a fresh boot, and what it emitted: status, headers
     * (but `Date`), body, whether it ended, the actions and fallback calls.
     *
     * @param array<string, string> $server
     * @param null|Closure(): void  $afterBoot a change to the booted plugin before the request
     *
     * @return array{status: null|int, headers: array<string, list<string>>, body: string, ended: bool, ran: list<string>, fallback: list<array{0: string, 1: string}>}
     */
    protected function answer(string $page, string $route, string $method = 'GET', array $server = [], ?Closure $afterBoot = null): array
    {
        $this->reboot();

        if ($afterBoot instanceof Closure) {
            $afterBoot();
        }

        unset($_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_X_PROBE'], $_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'], $_SERVER['HTTP_X_REQUESTED_WITH'], $_SERVER['CONTENT_TYPE']);

        if ($method === 'GET' || $method === 'OPTIONS') {
            $this->request('admin.php', ['page' => $page, 'route' => $route], $method, [], $server);
        } else {
            $this->request('admin.php', ['page' => $page, 'route' => $route], $method, ['_wpnonce' => $this->nonce()], ['HTTP_ORIGIN' => 'https://example.test', ...$server]);
        }

        $this->adminInit();
        $this->renderPage();

        $emitter = $this->emitter();
        $headers = $emitter->headers;
        unset($headers['Date'], $headers['X-Request-Id']);

        return [
            'status' => $emitter->status,
            'headers' => $headers,
            // Each request has its own id.
            'body' => preg_replace('#<code>[0-9a-f]{32}</code>#', '', $emitter->body),
            'ended' => $this->ended,
            'ran' => ThingsController::$ran,
            'fallback' => PageFallback::$calls,
        ];
    }
}
