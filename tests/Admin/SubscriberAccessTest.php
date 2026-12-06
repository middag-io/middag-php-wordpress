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

use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Tests\Runtime\Fixture\Admin\PageFallback;
use Middag\WordPress\Tests\Runtime\Fixture\Admin\ThingsController;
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
