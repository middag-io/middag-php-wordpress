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

use LogicException;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\WordPress\Admin\AdminPageFallbackInterface;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Admin\MenuPage;
use Middag\WordPress\Admin\SubMenuPage;
use Middag\WordPress\Tests\Runtime\Fixture\Admin\PageFallback;
use Middag\WordPress\Tests\Runtime\Fixture\Admin\ThingsController;
use Middag\WordPress\Tests\Runtime\Fixture\AdminKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * WP-008 rules 10 and 23, through the real compiled kernel of a product: the
 * menu receives the mapped capability of a domain key, an unmapped key fails
 * the registration, and every admin page request is decided by the kernel's
 * access gate on the page's requirement joined with the action's, the
 * fallback included.
 *
 * @internal
 */
#[CoversClass(AdminRouteRegistrar::class)]
final class AdminRouteRegistrarTest extends AdminEntryTestCase
{
    #[Test]
    public function slugsDeriveFromComponentName(): void
    {
        AdminKernel::init();

        self::assertSame('admin-fixture', $this->registrar()->menuSlug());
        self::assertSame('admin-fixture-things', $this->registrar()->submenuSlug('things'));
    }

    #[Test]
    public function menuReceivesTheMappedCapability(): void
    {
        $this->boot();

        self::assertSame(AdminKernel::CAPABILITIES['things.view'], $GLOBALS['__wp_test_admin_menus']['admin-fixture']['capability']);
        self::assertSame(AdminKernel::CAPABILITIES['things.report'], $GLOBALS['__wp_test_admin_submenus']['admin-fixture-reports']['capability']);
        self::assertSame('admin-fixture', $GLOBALS['__wp_test_admin_submenus']['admin-fixture-things']['parent_slug']);
        self::assertCount(3, $this->registrar()->pageHookSuffixes());
    }

    #[Test]
    public function aSubPageWithANullKeyUsesTheMainPageKey(): void
    {
        $this->boot();

        self::assertSame(AdminKernel::CAPABILITIES['things.view'], $GLOBALS['__wp_test_admin_submenus']['admin-fixture-things']['capability']);
    }

    #[Test]
    public function anUnmappedKeyFailsTheRegistration(): void
    {
        AdminKernel::init();

        foreach ([
            [new MenuPage('Admin fixture', 'Admin fixture', 'manage_options'), []],
            [new MenuPage('Admin fixture', 'Admin fixture', 'things.view'), [new SubMenuPage('other', 'Other', 'Other', '/', 'things.unknown')]],
        ] as [$main, $subPages]) {
            try {
                $this->registrar()->register($main, $subPages);
                self::fail('An unmapped capability key must fail the registration.');
            } catch (LogicException $logicException) {
                self::assertStringContainsString('is not in the capability map', $logicException->getMessage());
            }
        }

        // No page reached WordPress: there is no default capability.
        self::assertSame([], $GLOBALS['__wp_test_admin_menus']);
        self::assertSame([], $GLOBALS['__wp_test_admin_submenus']);
    }

    #[Test]
    public function anUnregisteredPageIsDenied(): void
    {
        $this->grant('things.view', 'things.report');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-ghost', 'route' => '/things']);

        $this->adminInit();
        $this->renderPage();

        self::assertSame([], ThingsController::$ran);
        self::assertSame([], PageFallback::$calls);
        self::assertNull($this->emitter()->status);
        self::assertSame('', $this->emitter()->body);
    }

    #[Test]
    public function theGateDecidesAnAdminRequest(): void
    {
        // No capability: the gate refuses before the controller, and the
        // refusal is the framework's 403, emitted on admin_init.
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things']);

        $this->adminInit();

        self::assertTrue($this->ended);
        self::assertSame(403, $this->emitter()->status);
        self::assertSame([], ThingsController::$ran);

        // A logged-out user (WordPress resolved none) is refused too.
        $GLOBALS['__wp_test_logged_in'] = false;
        $GLOBALS['__wp_test_user_id'] = 0;
        $this->grant('things.view');
        $this->reboot();
        $this->request('admin.php', ['page' => 'admin-fixture-things']);

        $this->adminInit();

        self::assertTrue($this->ended);
        self::assertSame(401, $this->emitter()->status);
        self::assertSame([], ThingsController::$ran);
    }

    #[Test]
    public function aPostWithoutTheNonceIsRefusedByTheGate(): void
    {
        $this->grant('things.view');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things'], 'POST', ['name' => 'x'], ['HTTP_ORIGIN' => 'https://example.test']);

        $this->adminInit();

        self::assertTrue($this->ended);
        self::assertSame(403, $this->emitter()->status);
        self::assertStringContainsString('CSRF token mismatch', $this->emitter()->body);
        self::assertSame([], ThingsController::$ran);
    }

    #[Test]
    public function anActionCsrfOptOutPassesAnUnsafeRequestWithoutAToken(): void
    {
        // The joined requirement keeps the action's #[Csrf(disabled: true)]:
        // the gate does not ask a POST to it for a nonce.
        $this->grant('things.view');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/hook'], 'POST', ['name' => 'x'], ['HTTP_ORIGIN' => 'https://example.test']);

        $this->adminInit();

        self::assertTrue($this->ended);
        self::assertSame(204, $this->emitter()->status);
        self::assertSame(['hook'], ThingsController::$ran);
    }

    #[Test]
    public function anActionCsrfIdIsTheNonceTheGateChecks(): void
    {
        // The joined requirement keeps the action's #[Csrf(id: 'remove_thing')]:
        // the nonce of that id passes the gate.
        $this->grant('things.view');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/remove'], 'POST', ['_wpnonce' => wp_create_nonce('admin-fixture:remove_thing')], ['HTTP_ORIGIN' => 'https://example.test']);

        $this->adminInit();

        self::assertTrue($this->ended);
        self::assertSame(204, $this->emitter()->status);
        self::assertSame(['remove'], ThingsController::$ran);

        // The nonce of the default id does not.
        $this->reboot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/remove'], 'POST', ['_wpnonce' => $this->nonce()], ['HTTP_ORIGIN' => 'https://example.test']);

        $this->adminInit();

        self::assertTrue($this->ended);
        self::assertSame(403, $this->emitter()->status);
        self::assertStringContainsString('CSRF token mismatch', $this->emitter()->body);
        self::assertSame([], ThingsController::$ran);
    }

    #[Test]
    public function thePageRequirementJoinsTheActionRequirement(): void
    {
        // An action with no #[Auth] of its own (login only for the kernel's
        // listener) is still behind the page's capability.
        $this->grant('things.report');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/open']);
        $this->adminInit();

        self::assertSame(403, $this->emitter()->status);
        self::assertSame([], ThingsController::$ran);

        // The action passes (audit: things.report), the page does not
        // (things: things.view).
        $this->reboot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/audit']);
        $this->adminInit();

        self::assertSame(403, $this->emitter()->status);
        self::assertSame([], ThingsController::$ran);

        // The page passes (things: things.view), the action does not
        // (audit: things.report).
        $GLOBALS['__wp_test_caps'] = [];
        $this->grant('things.view');
        $this->reboot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/audit']);
        $this->adminInit();

        self::assertSame(403, $this->emitter()->status);
        self::assertSame([], ThingsController::$ran);

        // Both granted: the action runs.
        $this->grant('things.report');
        $this->reboot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/audit']);
        $this->adminInit();
        $this->renderPage();

        self::assertSame(200, $this->emitter()->status);
        self::assertSame(['audit'], ThingsController::$ran);
        self::assertSame('<p>audit</p>', $this->emitter()->body);
    }

    #[Test]
    public function theActionRequirementIsJoinedIntoTheEntrysOneDecision(): void
    {
        // The admin entry renders with a recording renderer; the kernel keeps
        // the product's. An action stricter than its page (audit:
        // things.report, page things: things.view) is refused by the entry's
        // single decision, before the kernel and its listener.
        RecordingRenderer::$statuses = [];
        AdminKernel::$change = static function (ContainerBuilder $builder): void {
            self::useRecordingEmitter($builder);
            $builder->register('test.recording_renderer', RecordingRenderer::class)
                ->setArguments([new Reference(ExceptionRendererInterface::class)]);
            $builder->getDefinition(AdminRouteRegistrar::class)->replaceArgument(7, new Reference('test.recording_renderer'));
        };
        $this->grant('things.view');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/audit']);

        $this->adminInit();

        self::assertTrue($this->ended);
        self::assertSame(403, $this->emitter()->status);
        self::assertSame([403], RecordingRenderer::$statuses);
        self::assertSame([], ThingsController::$ran);
    }

    #[Test]
    public function theFallbackIsGated(): void
    {
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/nowhere']);
        $this->adminInit();

        self::assertSame(403, $this->emitter()->status);
        self::assertSame([], PageFallback::$calls);

        $this->grant('things.view');
        $this->reboot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/nowhere']);
        $this->adminInit();
        $this->renderPage();

        self::assertSame([['admin-fixture-things', '/things/nowhere']], PageFallback::$calls);
        self::assertSame(200, $this->emitter()->status);
        self::assertSame('<p>fallback</p>', $this->emitter()->body);
        self::assertSame([], ThingsController::$ran);
    }

    #[Test]
    public function anUnsafeRequestNeverReachesTheFallback(): void
    {
        $this->grant('things.view');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/nowhere'], 'POST', ['_wpnonce' => $this->nonce()], ['HTTP_ORIGIN' => 'https://example.test']);

        $this->adminInit();

        self::assertTrue($this->ended);
        self::assertSame(404, $this->emitter()->status);
        self::assertSame([], PageFallback::$calls);
    }

    #[Test]
    public function withoutAFallbackTheEntryAnswers404(): void
    {
        AdminKernel::$change = static function (ContainerBuilder $builder): void {
            self::useRecordingEmitter($builder);
            $builder->removeAlias(AdminPageFallbackInterface::class);
        };
        $this->grant('things.view');
        $this->boot();
        $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => '/things/nowhere']);

        $this->adminInit();

        self::assertTrue($this->ended);
        self::assertSame(404, $this->emitter()->status);
        self::assertSame([], PageFallback::$calls);
    }

    #[Test]
    public function theEarlyEntryIgnoresAdminPostAndAdminAjax(): void
    {
        $this->grant('things.view');
        $this->boot();

        foreach (['admin-post.php', 'admin-ajax.php'] as $script) {
            $this->request($script, ['page' => 'admin-fixture-things', 'route' => '/nowhere'], 'POST', ['_wpnonce' => $this->nonce()]);
            $this->adminInit();
        }

        self::assertFalse($this->ended);
        self::assertNull($this->emitter()->status);
        self::assertSame([], ThingsController::$ran);
        self::assertSame([], PageFallback::$calls);
    }
}
