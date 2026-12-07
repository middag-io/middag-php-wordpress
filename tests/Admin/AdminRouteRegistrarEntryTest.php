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
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use Middag\WordPress\Tests\Runtime\Fixture\Admin\ThingsController;
use Middag\WordPress\Tests\Runtime\Fixture\AdminKernel;
use Middag\WordPress\Tests\Runtime\Fixture\TerminateRecorder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * WP-007 rules 2, 3 and 13 and WP-008 rule 23, through the real compiled
 * kernel of a plugin: the early entry acts only on `admin.php` with a page
 * the plugin registered, handles each page request once on `admin_init`,
 * splits a 200 render (head on `admin_init`, body in the shell) and emits any
 * other response on `admin_init` before it ends the request.
 *
 * @internal
 */
#[CoversClass(AdminRouteRegistrar::class)]
#[CoversClass(WpKernel::class)]
final class AdminRouteRegistrarEntryTest extends AdminEntryTestCase
{
    #[Test]
    public function theEarlyEntryActsOnlyOnItsOwnAdminPhpPage(): void
    {
        $this->grant('things.view');
        $this->boot();

        // admin_init fires in admin-post.php and admin-ajax.php too, before
        // any login check: a page slug sent there reaches no route.
        foreach (['admin-post.php', 'admin-ajax.php', 'options.php'] as $script) {
            $this->request($script, ['page' => 'admin-fixture-things', 'action' => 'anything']);
            $this->adminInit();
        }

        // admin.php with another plugin's slug, or with none.
        $this->request('admin.php', ['page' => 'another-plugin']);
        $this->adminInit();
        $this->request('admin.php', []);
        $this->adminInit();

        self::assertSame([], ThingsController::$ran);
        self::assertNull($this->emitter()->status);
        self::assertFalse($this->ended);

        $this->request('admin.php', ['page' => 'admin-fixture-things']);
        $this->adminInit();

        self::assertSame(['index'], ThingsController::$ran);
    }

    #[Test]
    public function everyPageRequestIsHandledOnceOnAdminInit(): void
    {
        $this->grant('things.view');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things']);

        $this->adminInit();
        $this->adminInit();
        $this->renderPage();

        // The shell callback emits the kept body and calls no kernel.
        self::assertSame(['index'], ThingsController::$ran);
        self::assertSame('<p>things</p>', $this->emitter()->body);
    }

    #[Test]
    public function aRenderSendsHeadersAndCookiesOnAdminInitAndKeepsTheBody(): void
    {
        $this->grant('things.view');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things']);

        $this->adminInit();

        $emitter = $this->emitter();
        self::assertFalse($this->ended, 'WordPress ends a rendered admin page.');
        self::assertSame(200, $emitter->status);
        self::assertSame(['index'], $emitter->headers['X-Things'] ?? null);
        self::assertCount(1, $emitter->headers['Set-Cookie'] ?? []);
        self::assertStringStartsWith('things_seen=1', $emitter->headers['Set-Cookie'][0]);
        self::assertSame('', $emitter->body, 'The body waits for the shell.');
        self::assertNotEmpty($GLOBALS['__wp_test_actions']['shutdown'] ?? [], 'terminate() is armed on shutdown.');

        $this->renderPage();
        self::assertSame('<p>things</p>', $emitter->body);

        // A second render prints nothing: the body leaves once.
        $this->renderPage();
        self::assertSame('<p>things</p>', $emitter->body);
    }

    #[Test]
    public function earlyEntryTerminatesThenEndsTheRequest(): void
    {
        $this->grant('things.view');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/data']);

        $this->adminInit();

        // A 200 that is not an HTML render (JSON here) is emitted whole on
        // admin_init and the request ends there.
        self::assertTrue($this->ended);
        self::assertSame(['data'], ThingsController::$ran);
        self::assertSame(200, $this->emitter()->status);
        self::assertSame('{"things":[]}', $this->emitter()->body);
        self::assertEmpty($GLOBALS['__wp_test_actions']['shutdown'] ?? [], 'The kernel terminated before the end, not on shutdown.');
    }

    #[Test]
    public function aRedirectAfterPostCarriesItsLocation(): void
    {
        $this->grant('things.view');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things'], 'POST', ['name' => "O'Brien", '_wpnonce' => $this->nonce()], ['HTTP_ORIGIN' => 'https://example.test']);

        $this->adminInit();

        self::assertTrue($this->ended);
        self::assertSame(['store'], ThingsController::$ran);
        self::assertSame(303, $this->emitter()->status);
        self::assertSame(['/wp-admin/admin.php?page=admin-fixture-things&saved=O%27Brien'], $this->emitter()->headers['Location'] ?? null);
    }

    #[Test]
    public function aRedirectOnAPlainAdminGetKeepsItsLocation(): void
    {
        $this->grant('things.view');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => 'things/legacy']);

        $this->adminInit();

        self::assertTrue($this->ended);
        self::assertSame(['legacy'], ThingsController::$ran);
        self::assertSame(302, $this->emitter()->status);
        self::assertSame(['/wp-admin/admin.php?page=admin-fixture-things'], $this->emitter()->headers['Location'] ?? null);
    }

    #[Test]
    public function anInertiaRequestIsEmittedOnAdminInitAndEndsTheRequest(): void
    {
        $this->grant('things.view');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things'], 'GET', [], ['HTTP_X_INERTIA' => 'true']);

        $this->adminInit();

        self::assertTrue($this->ended);
        self::assertSame(['index'], ThingsController::$ran);
        self::assertSame('<p>things</p>', $this->emitter()->body);
    }

    #[Test]
    public function anInvalidMethodOverrideAnswers400AndNeverReachesTheFallback(): void
    {
        $this->grant('things.view');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/nowhere'], 'POST', [], ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'NOT A METHOD']);

        $this->adminInit();

        self::assertTrue($this->ended);
        self::assertSame(400, $this->emitter()->status);
        self::assertSame([], ThingsController::$ran);
    }

    #[Test]
    public function usesTheFactoryOncePerEntry(): void
    {
        $this->recordTerminate();
        TerminateRecorder::$requests = [];
        $this->grant('things.view');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/data', 'probe' => 'physical']);

        $this->adminInit();
        // A second admin_init in the same request, with other superglobals:
        // the entry built its request once and handles nothing more.
        $_GET = ['page' => 'admin-fixture-things', 'route' => '/things/other'];
        $this->adminInit();

        self::assertCount(1, TerminateRecorder::$requests);
        $request = TerminateRecorder::$requests[0];
        self::assertSame(WpSurface::Admin->value, $request->attributes->get(WpRequestFactory::SURFACE_ATTRIBUTE), 'built by WpRequestFactory::fromGlobals(WpSurface::Admin)');
        self::assertSame('/things/data', $request->getPathInfo(), 'then retargeted by forRoute()');
        self::assertSame('physical', $request->query->get('probe'), 'with the bags of the physical request');
        self::assertSame($_SERVER['REQUEST_URI'], $request->getRequestUri(), "and the browser's URL, the url of an Inertia page");
        self::assertSame(['data'], ThingsController::$ran);
    }

    #[Test]
    public function theShellEmitsTheKeptRenderThroughTheAdminShellEmitter(): void
    {
        AdminKernel::$change = static function (ContainerBuilder $builder): void {
            self::useRecordingEmitter($builder);
            $builder->register('test.shell_logger', RecordingLogger::class)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
            $builder->setAlias(LoggerInterface::class, 'test.shell_logger');
        };
        $this->grant('things.view');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things']);

        $this->adminInit();
        self::assertSame(200, $this->emitter()->status, 'the headers left on admin_init');
        // WordPress printed admin-header.php since.
        $this->emitter()->sentAt = '/var/www/wp-admin/admin-header.php:14';
        $this->renderPage();

        self::assertNotSame('', $this->emitter()->body, 'the body goes out in the shell');
        $logger = AdminKernel::get('test.shell_logger');
        self::assertInstanceOf(RecordingLogger::class, $logger);
        $levels = array_column(array_filter($logger->records, static fn (array $record): bool => str_starts_with($record['message'], 'Headers were already sent')), 'level');
        self::assertSame(['debug'], $levels, 'expected in the shell, so debug and never warning');
    }

    #[Test]
    public function aWholeResponseTerminatesTheKernelBeforeTheEnd(): void
    {
        $this->recordTerminate();
        $this->grant('things.view');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/data']);

        $this->adminInit();

        self::assertTrue($this->ended);
        self::assertSame([['/things/data', 200]], TerminateRecorder::$terminated);
    }

    #[Test]
    public function aSplitRenderTerminatesTheKernelOnShutdown(): void
    {
        $this->recordTerminate();
        $this->grant('things.view');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things']);

        $this->adminInit();
        $this->renderPage();

        self::assertFalse($this->ended);
        self::assertSame([], TerminateRecorder::$terminated, 'The kernel terminates after the shell, not on admin_init.');

        $GLOBALS['__wp_test_current_action'] = 'shutdown';
        do_action('shutdown');

        self::assertSame([['/things', 200]], TerminateRecorder::$terminated);
    }

    #[Test]
    public function aStreamedResponseIsEmittedWholeOnAdminInit(): void
    {
        $this->grant('things.view');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/stream']);

        // A streamed 200 with no Content-Type (the kernel then gives it
        // text/html) would pass as an HTML render; a streamed body is never
        // kept for the shell.
        $this->adminInit();

        self::assertSame('<p>streamed</p>', $this->emitter()->body);
        self::assertTrue($this->ended);
        self::assertSame(['stream'], ThingsController::$ran);
        self::assertSame(200, $this->emitter()->status);
        self::assertEmpty($GLOBALS['__wp_test_actions']['shutdown'] ?? [], 'Nothing is kept for the shell.');
    }

    #[Test]
    public function aFileResponseIsEmittedWholeOnAdminInit(): void
    {
        $html = "<!DOCTYPE html>\n<html><body><p>file</p></body></html>\n";
        $file = sys_get_temp_dir() . '/mdg-admin-file-' . bin2hex(random_bytes(6)) . '.html';
        file_put_contents($file, $html);
        ThingsController::$file = $file;

        try {
            // A file with text/html, or with no Content-Type (the kernel then
            // guesses text/html from the file), would pass as an HTML
            // render; a file body is never kept for the shell.
            foreach (['text/html; charset=UTF-8', null] as $type) {
                ThingsController::$fileType = $type;
                $this->grant('things.view');
                $this->reboot();
                $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/file']);

                $this->adminInit();

                self::assertTrue($this->ended, sprintf('Content-Type %s', $type ?? 'none'));
                self::assertSame(['file'], ThingsController::$ran);
                self::assertSame(200, $this->emitter()->status);
                self::assertSame($html, $this->emitter()->body);
                self::assertEmpty($GLOBALS['__wp_test_actions']['shutdown'] ?? [], 'Nothing is kept for the shell.');
            }
        } finally {
            ThingsController::$file = '';
            ThingsController::$fileType = null;
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * Record each `kernel.terminate` of the plugin's kernel.
     */
    private function recordTerminate(): void
    {
        TerminateRecorder::$terminated = [];
        AdminKernel::$change = static function (ContainerBuilder $builder): void {
            self::useRecordingEmitter($builder);
            $builder->register(TerminateRecorder::class, TerminateRecorder::class)->addTag('kernel.event_subscriber');
        };
    }
}
