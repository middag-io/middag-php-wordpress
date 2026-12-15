<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use Closure;
use LogicException;
use Middag\Framework\Http\Inertia\InertiaConfiguration;
use Middag\Framework\Http\Inertia\InertiaVersionManager;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Http\Inertia\InertiaAdapter;
use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Http\ConfigurableRestRequest;
use Middag\WordPress\Tests\Http\RecordingEmitter;
use Middag\WordPress\Tests\Http\Routing\FrontEntryTestCase;
use Middag\WordPress\Tests\Http\TerminateSignal;
use Middag\WordPress\Tests\Runtime\Fixture\AccessKit\KitController;
use Middag\WordPress\Tests\Runtime\Fixture\AccessKitKernel;
use Middag\WordPress\Tests\Runtime\Fixture\AdminKernel;
use Middag\WordPress\Tests\Runtime\Fixture\Front\TokenPageController;
use Middag\WordPress\Tests\Runtime\Fixture\FrontKernel;
use Middag\WordPress\Tests\Runtime\Fixture\FrontTwinKernel;
use Middag\WordPress\Tests\Runtime\Fixture\RequestTypeRecorder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use WP_REST_Request;

/**
 * WP-011, "Serving plugin": the plugin entry is the registered handler
 * WordPress dispatches (the admin page on `admin_init`, the matched front
 * route on `template_redirect`, the outermost REST route), recorded when it
 * is reached and never earlier. Only that entry handles a main request;
 * every other handling in the request is a sub-request.
 *
 * @internal
 */
#[CoversClass(WpKernel::class)]
#[CoversClass(WpRestKernel::class)]
#[CoversClass(AdminRouteRegistrar::class)]
final class ServingPluginTest extends FrontEntryTestCase
{
    private const string SERVED_ROUTE = '/access-kit/v1/open';

    private const string ADMIN_RECORDER = 'test.serving_admin_emitter';

    private const string TWIN_RECORDER = 'test.serving_twin_emitter';

    protected function setUp(): void
    {
        parent::setUp();
        RequestTypeRecorder::$handled = [];
        $front = FrontKernel::$change;
        FrontKernel::$change = static function (ContainerBuilder $builder) use ($front): void {
            if ($front instanceof Closure) {
                $front($builder);
            }

            self::recordTypes($builder, FrontKernel::COMPONENT);
            // The guest's adapter, read by id as a shortcode would reach it.
            if ($builder->hasDefinition(InertiaAdapter::class)) {
                $builder->getDefinition(InertiaAdapter::class)->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
            }
        };
        AdminKernel::$change = static function (ContainerBuilder $builder): void {
            RecordingEmitter::wire($builder, AdminRouteRegistrar::class, 9, 13, self::ADMIN_RECORDER);
            self::recordTypes($builder, 'admin-fixture');
        };
        FrontTwinKernel::$change = static function (ContainerBuilder $builder): void {
            RecordingEmitter::wire($builder, PublicRouteRegistrar::class, 6, 9, self::TWIN_RECORDER);
            self::recordTypes($builder, FrontTwinKernel::COMPONENT);
        };
    }

    protected function tearDown(): void
    {
        AdminKernel::$change = null;
        FrontTwinKernel::$change = null;
        InertiaVersionManager::reset();
        unset($GLOBALS['pagenow'], $GLOBALS['__wp_test_serving_rest'], $GLOBALS['wp'], $_SERVER['REQUEST_METHOD'], $_GET['_method'], $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']);
        parent::tearDown();
    }

    #[Test]
    public function theAdminPageHandlerServes(): void
    {
        $this->serveTheAdminPage();

        self::assertSame('admin-fixture', WpKernel::servingComponent());
        self::assertSame([['admin-fixture', 'main']], RequestTypeRecorder::$handled);
    }

    #[Test]
    public function theFrontRouteServesAfterParseRequest(): void
    {
        $this->boot();
        $this->request('/hello');
        self::assertNull(WpKernel::servingComponent(), 'parse_request matched the rule; the handler is not reached yet');

        $this->templateRedirect();

        self::assertSame(FrontKernel::COMPONENT, WpKernel::servingComponent());
        self::assertSame([[FrontKernel::COMPONENT, 'main']], RequestTypeRecorder::$handled);
    }

    #[Test]
    public function aCallbackBeforeParseRequestDoesNotFixTheServingPlugin(): void
    {
        $this->boot();
        AdminKernel::init();

        foreach (['wp_loaded', 'parse_request'] as $action) {
            $GLOBALS['__wp_test_current_action'] = $action;
            do_action($action);
            // An early call of the front entry finds no matched rule and claims nothing.
            $this->registrar()->dispatch();
        }

        self::assertNull(WpKernel::servingComponent());
        self::assertSame([], RequestTypeRecorder::$handled);
    }

    #[Test]
    public function twoPluginsWithTheSameRegexHaveOneServingPlugin(): void
    {
        // Both plugins add the same regexes on init.
        FrontTwinKernel::init();
        $this->boot();
        // WordPress stores one rule per regex, the last added: FrontKernel's.
        $twin = FrontTwinKernel::get(self::TWIN_RECORDER);
        self::assertInstanceOf(RecordingEmitter::class, $twin);
        $stored = [];

        foreach ($GLOBALS['__wp_test_rewrite_rules'] as $rule) {
            $stored[$rule['regex']] = $rule;
        }

        $GLOBALS['__wp_test_rewrite_rules'] = array_values($stored);
        $this->request('/hello');

        $this->templateRedirectCatching();

        self::assertSame(FrontKernel::COMPONENT, WpKernel::servingComponent());
        self::assertSame([[FrontKernel::COMPONENT, 'main']], RequestTypeRecorder::$handled, 'the plugin whose rule WordPress kept, once');
        self::assertNull($twin->status, 'the other plugin never handled the request');
    }

    #[Test]
    public function theOutermostRestRouteServes(): void
    {
        $GLOBALS['__wp_test_serving_rest'] = true;
        $rest = $this->restKernel();
        $outermost = $this->servedRestRequest();
        $rest->recordOutermost(null, null, $outermost);

        self::assertSame(200, $rest->handle(KitController::class, 'open', $outermost)->get_status());

        self::assertSame(AccessKitKernel::COMPONENT, WpKernel::servingComponent());
        self::assertCount(1, $GLOBALS['__wp_test_actions']['shutdown'] ?? [], 'the main request terminates on shutdown');
    }

    #[Test]
    public function aDispatchBeforeTheOuterOneIsNotTheOutermost(): void
    {
        $GLOBALS['__wp_test_serving_rest'] = true;
        $rest = $this->restKernel();
        $outermost = $this->servedRestRequest();
        // A rest_do_request() on rest_api_init, rest_authentication_errors or a
        // CORS filter reaches rest_pre_dispatch before the served request.
        $early = $this->restRequest();
        $early->set_route('/other/v1/settings');

        $rest->recordOutermost(null, null, $early);
        $rest->recordOutermost(null, null, $outermost);

        self::assertSame(200, $rest->handle(KitController::class, 'open', $early)->get_status());
        self::assertNull(WpKernel::servingComponent(), 'the early dispatch is a sub-request');
        self::assertSame(200, $rest->handle(KitController::class, 'open', $outermost)->get_status());
        self::assertSame(AccessKitKernel::COMPONENT, WpKernel::servingComponent(), 'the served route still serves');
    }

    #[Test]
    public function aDispatchOfTheServedRouteWithAnotherMethodIsNotTheOutermost(): void
    {
        $GLOBALS['__wp_test_serving_rest'] = true;
        $rest = $this->restKernel();
        $outermost = $this->servedRestRequest();
        $early = $this->restRequest();
        $early->set_route(self::SERVED_ROUTE);
        $early->set_method('POST');

        $rest->recordOutermost(null, null, $early);
        $rest->recordOutermost(null, null, $outermost);

        $rest->handle(KitController::class, 'open', $early);
        self::assertNull(WpKernel::servingComponent());
        $rest->handle(KitController::class, 'open', $outermost);
        self::assertSame(AccessKitKernel::COMPONENT, WpKernel::servingComponent());
    }

    #[Test]
    public function theServedMethodHonoursTheOverridesOfServeRequest(): void
    {
        $GLOBALS['__wp_test_serving_rest'] = true;
        $rest = $this->restKernel();
        $outermost = $this->servedRestRequest();
        $outermost->set_method('DELETE');
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'PUT';
        $_GET['_method'] = 'delete';
        $rest->recordOutermost(null, null, $outermost);

        $rest->handle(KitController::class, 'open', $outermost);

        self::assertSame(AccessKitKernel::COMPONENT, WpKernel::servingComponent(), '_method wins over the header, as in serve_request()');
    }

    #[Test]
    public function aBatchItemIsASubRequest(): void
    {
        $GLOBALS['__wp_test_serving_rest'] = true;
        $rest = $this->restKernel();
        // The batch route is the outermost dispatch; its items are not.
        $batch = new WP_REST_Request();
        $rest->recordOutermost(null, null, $batch);
        $rest->recordOutermost(null, null, $item = $this->restRequest());

        self::assertSame(200, $rest->handle(KitController::class, 'open', $item)->get_status());

        self::assertNull(WpKernel::servingComponent());
        self::assertSame([], $GLOBALS['__wp_test_actions']['shutdown'] ?? [], 'a sub-request arms no terminate');
    }

    #[Test]
    public function anotherPluginInsideThePageIsASubRequestWithItsOwnSession(): void
    {
        $this->serveTheAdminPage();
        // Inside that page another plugin dispatches its REST route with
        // rest_do_request(): not a request WordPress serves as REST. Its own
        // session follows the sub-request (WP-013,
        // WpSessionResponseListenerTest::aGuestSubRequestPersistsItsOwnSession).
        $rest = $this->restKernel();
        $nested = $this->restRequest();
        $rest->recordOutermost(null, null, $nested);

        self::assertSame(200, $rest->handle(KitController::class, 'open', $nested)->get_status());

        self::assertSame('admin-fixture', WpKernel::servingComponent(), 'the guest never takes over the serving plugin');
        self::assertSame([], $GLOBALS['__wp_test_actions']['shutdown'] ?? [], 'the guest arms no terminate: the serving plugin terminated its own');
    }

    #[Test]
    public function aRequestTheListenerDidNotRecordIsRefusedOnView(): void
    {
        $this->serveTheAdminPage();
        $this->boot();
        $guest = FrontKernel::get(InertiaAdapter::class);
        self::assertInstanceOf(InertiaAdapter::class, $guest);

        // A guest plugin's shortcode renders an Inertia page into the served page.
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('renders an Inertia page only for the main request its kernel serves');

        $guest->render('Front/Fragment');
    }

    #[Test]
    public function aDuplicatedRequestIsRefused(): void
    {
        $GLOBALS['__wp_test_serving_rest'] = true;
        $rest = $this->restKernel();
        $outermost = $this->servedRestRequest();
        $rest->recordOutermost(null, null, $outermost);
        $rest->handle(KitController::class, 'open', $outermost);

        // The same outermost route handled a second time is not the main request again.
        $rest->handle(KitController::class, 'open', $outermost);

        self::assertCount(1, $GLOBALS['__wp_test_actions']['shutdown'] ?? []);
        self::assertFalse(WpKernel::claimMainRequest(AccessKitKernel::COMPONENT), 'the main request of the process was handed out once');
    }

    #[Test]
    public function onlyTheServingEntryHandlesAMainRequest(): void
    {
        $this->serveTheAdminPage();
        // A front entry of another plugin reached in the same request.
        $this->boot();
        $this->request('/hello');
        $this->templateRedirectCatching();

        self::assertSame([['admin-fixture', 'main'], [FrontKernel::COMPONENT, 'sub']], RequestTypeRecorder::$handled);
    }

    #[Test]
    #[DataProvider('guestPages')]
    public function aSubRequestThatEmbedsATokenIsMarkedPrivate(string $path, bool $private): void
    {
        FrontKernel::$routes = static function (PublicRouteRegistrar $public): void {
            $public->addRoute('form', '/token/form', TokenPageController::class, 'form', [], ['GET']);
            $public->addRoute('plain', '/token/plain', TokenPageController::class, 'plain', [], ['GET']);
        };
        $this->serveTheAdminPage();
        // The guest's public page, reached in the served request: a sub-request,
        // which the framework's session cache control (main request only) skips.
        $this->boot();
        $this->request($path);
        $this->templateRedirectCatching();

        self::assertSame([['admin-fixture', 'main'], [FrontKernel::COMPONENT, 'sub']], RequestTypeRecorder::$handled);
        self::assertSame(200, $this->emitter()->status);
        $cacheControl = $this->emitter()->headers['Cache-Control'][0] ?? '';

        if ($private) {
            self::assertStringContainsString('private', $cacheControl, 'a sub-request response that embeds a token or used the session is never stored by a shared cache');
            self::assertStringContainsString('max-age=0', $cacheControl);
            self::assertStringNotContainsString('public', $cacheControl);
        } else {
            self::assertStringContainsString('public', $cacheControl, 'a page that embeds neither keeps its directives');
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function guestPages(): iterable
    {
        yield 'a form with a nonce' => ['/token/form', true];

        yield 'neither' => ['/token/plain', false];
    }

    #[Test]
    public function theServingPageKeepsItsInertiaConfiguration(): void
    {
        // Each plugin builds its own Inertia configuration; the asset version
        // is process-wide in the framework, so a guest that ran its listener
        // would replace the serving page's.
        $admin = AdminKernel::$change;
        AdminKernel::$change = static function (ContainerBuilder $builder) use ($admin): void {
            $admin?->__invoke($builder);
            $builder->register(InertiaConfiguration::class, InertiaConfiguration::class)->setArguments(['admin-v1']);
        };
        $front = FrontKernel::$change;
        FrontKernel::$change = static function (ContainerBuilder $builder) use ($front): void {
            $front?->__invoke($builder);
            $builder->register(InertiaConfiguration::class, InertiaConfiguration::class)->setArguments(['guest-v9']);
        };

        $this->serveTheAdminPage();
        self::assertStringEndsWith('admin-v1', InertiaVersionManager::getVersion(), "the serving page's listener set its version");

        // The guest's front entry and a hook of its own run in the served request.
        $this->boot();
        $this->request('/hello');
        $this->templateRedirectCatching();

        self::assertSame([['admin-fixture', 'main'], [FrontKernel::COMPONENT, 'sub']], RequestTypeRecorder::$handled);
        self::assertStringEndsWith('admin-v1', InertiaVersionManager::getVersion(), "the guest's sub-request never touches the serving page's configuration");
    }

    #[Test]
    public function aGuestPluginWritesNothingIntoTheServingResponse(): void
    {
        $this->serveTheAdminPage();
        $served = $this->adminRecorder();
        $headers = $served->headers;
        $status = $served->status;

        // The guest's entry, a nested REST dispatch and a shortcode, all in
        // the served page: each is a sub-request of the guest.
        $this->boot();
        $this->request('/hello');
        $this->templateRedirectCatching();
        $rest = $this->restKernel();
        $nested = $this->restRequest();
        $rest->recordOutermost(null, null, $nested);
        $rest->handle(KitController::class, 'open', $nested);

        $shortcode = static function (): string {
            $guest = FrontKernel::get(InertiaAdapter::class);

            try {
                return $guest instanceof InertiaAdapter ? (string) $guest->render('Front/Fragment')->getContent() : '';
            } catch (LogicException) {
                return 'refused';
            }
        };

        self::assertSame('refused', $shortcode(), "the guest's Inertia listener recorded nothing to render into");
        self::assertSame([['admin-fixture', 'main'], [FrontKernel::COMPONENT, 'sub']], RequestTypeRecorder::$handled, "the guest's main-request listeners (Inertia, flash, CSRF token) never ran");
        self::assertSame($headers, $served->headers, 'the serving response carries no header, cookie or prop of the guest');
        self::assertSame($status, $served->status);
        self::assertSame('admin-fixture', WpKernel::servingComponent());
    }

    private static function recordTypes(ContainerBuilder $builder, string $component): void
    {
        $builder->register('test.request_types', RequestTypeRecorder::class)
            ->setArguments([$component])
            ->addTag('kernel.event_subscriber');
    }

    /**
     * WordPress serves the admin page of AdminKernel on `admin_init`.
     */
    private function serveTheAdminPage(): void
    {
        $GLOBALS['__wp_test_logged_in'] = true;
        $GLOBALS['__wp_test_user_id'] = 7;
        $GLOBALS['__wp_test_caps'][AdminKernel::CAPABILITIES['things.view']] = true;
        $GLOBALS['pagenow'] = 'admin.php';
        $_GET = ['page' => 'admin-fixture-things', 'route' => '/things/data'];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['SCRIPT_NAME'] = '/wp-admin/admin.php';
        $_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=admin-fixture-things&route=/things/data';
        AdminKernel::init();
        $GLOBALS['__wp_test_current_action'] = 'admin_menu';
        do_action('admin_menu');
        $GLOBALS['__wp_test_current_action'] = 'admin_init';

        try {
            $this->adminRecorder()->capture(static function (): void {
                do_action('admin_init');
            });
        } catch (TerminateSignal) {
            // A whole response ends the request.
        }

        $_GET = [];
    }

    private function adminRecorder(): RecordingEmitter
    {
        $recorder = AdminKernel::get(self::ADMIN_RECORDER);
        self::assertInstanceOf(RecordingEmitter::class, $recorder);

        return $recorder;
    }

    /**
     * `template_redirect` for every booted front plugin, ending or not.
     */
    private function templateRedirectCatching(): void
    {
        $GLOBALS['__wp_test_current_action'] = 'template_redirect';
        ob_start();

        try {
            do_action('template_redirect');
        } catch (TerminateSignal) {
            // A whole response ends the request.
        } finally {
            ob_end_clean();
        }
    }

    private function restKernel(): WpRestKernel
    {
        AccessKitKernel::init();
        $rest = AccessKitKernel::get(WpRestKernel::class);
        self::assertInstanceOf(WpRestKernel::class, $rest);

        return $rest;
    }

    /**
     * A request with the route and method WordPress serves: `rest_route` of
     * `$wp->query_vars` (with a trailing slash, which WordPress drops) and
     * the request line's method.
     */
    private function servedRestRequest(): ConfigurableRestRequest
    {
        $GLOBALS['wp'] = (object) ['query_vars' => ['rest_route' => self::SERVED_ROUTE . '/']];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $request = $this->restRequest();
        $request->set_route(self::SERVED_ROUTE);

        return $request;
    }

    private function restRequest(): ConfigurableRestRequest
    {
        $request = new ConfigurableRestRequest();
        $request->set_method('GET');

        return $request;
    }
}
