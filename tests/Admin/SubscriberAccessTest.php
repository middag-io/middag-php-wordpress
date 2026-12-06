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
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Security\WpCallbackGate;
use Middag\WordPress\Tests\Runtime\Fixture\Admin\PageFallback;
use Middag\WordPress\Tests\Runtime\Fixture\Admin\ThingsController;
use Middag\WordPress\Tests\Runtime\Fixture\AdminKernel;
use Middag\WordPress\Tests\Security\Fixture\CallbackActions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * WP-008: on WordPress any visitor can be a logged-in user, so a subscriber
 * (logged in, none of the product's capabilities) reaches no product route
 * through the admin entry.
 *
 * @internal
 */
#[CoversClass(AdminRouteRegistrar::class)]
#[CoversClass(WpCallbackGate::class)]
final class SubscriberAccessTest extends AdminEntryTestCase
{
    #[Test]
    public function aSubscriberWithoutTheCapabilityGets403OnAdminPhp(): void
    {
        foreach (['/things', '/things/open', '/things/audit', '/things/nowhere'] as $route) {
            $this->reboot();
            $this->request('admin.php', ['page' => 'admin-fixture-things', 'route' => $route]);
            $this->adminInit();

            self::assertTrue($this->ended, $route);
            self::assertSame(403, $this->emitter()->status, $route);
            self::assertSame([], ThingsController::$ran, $route);
            self::assertSame([], PageFallback::$calls, $route);
        }
    }

    #[Test]
    public function aSubscriberOnAdminPostWithThePageSlugNeverReachesTheRoute(): void
    {
        $this->assertTheScriptReachesNothing('admin-post.php');
    }

    #[Test]
    public function aSubscriberOnAdminAjaxWithThePageSlugNeverReachesTheRoute(): void
    {
        $this->assertTheScriptReachesNothing('admin-ajax.php');
    }

    #[Test]
    public function aSubscriberOnALoginOnlyHandlerExecutesNothing(): void
    {
        $this->boot();
        $gate = AdminKernel::get(WpCallbackGate::class);
        self::assertInstanceOf(WpCallbackGate::class, $gate);
        $ran = [];

        // The handler names an action that declares #[Auth] and no
        // capability: login alone is refused at every call, whatever the
        // caller holds.
        add_action('admin_post_admin_fixture_purge', static function () use ($gate, &$ran): void {
            $gate->enforce(CallbackActions::class, 'loginOnly', WpSurface::Admin, ['POST']);
            $ran[] = 'purge';
        });
        $this->request('admin-post.php', ['action' => 'admin_fixture_purge'], 'POST', ['_wpnonce' => $this->nonce()], ['HTTP_ORIGIN' => 'https://example.test']);

        try {
            do_action('admin_post_admin_fixture_purge');
            self::fail('The login-only handler ran.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString('requires login and declares no capability', $logicException->getMessage());
        }

        self::assertSame([], $ran);
    }

    private function assertTheScriptReachesNothing(string $script): void
    {
        $this->boot();

        foreach (['GET', 'POST'] as $method) {
            foreach (['', '/things', '/things/open', '/nowhere'] as $route) {
                $this->request($script, ['page' => 'admin-fixture-things', 'route' => $route, 'action' => 'admin_fixture'], $method, ['_wpnonce' => $this->nonce()]);
                $this->adminInit();
            }
        }

        self::assertFalse($this->ended);
        self::assertNull($this->emitter()->status);
        self::assertSame('', $this->emitter()->body);
        self::assertSame([], ThingsController::$ran);
        self::assertSame([], PageFallback::$calls);
    }
}
