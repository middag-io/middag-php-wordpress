<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Composition;

use LogicException;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\AdminKernel;
use Middag\WordPress\Tests\Runtime\Fixture\FrontKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../stubs/wp-request-stubs.php';

/**
 * WP-007, rule 2: the entry lines. A plugin kernel boots on `plugins_loaded`
 * and its `wire()` adds the documented hooks: the front routes on `init`
 * priority 5, the admin menu on `admin_menu`, and `handle()` on `admin_init`
 * and `template_redirect`, which are the only two actions it runs on. No
 * `Request` exists before `init`.
 *
 * @internal
 */
#[CoversClass(WpKernel::class)]
final class WireEntriesTest extends TestCase
{
    protected function setUp(): void
    {
        WpKernel::resetAll();
        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['__wp_test_did_action'] = ['init' => 0];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        unset($GLOBALS['__wp_test_actions'], $GLOBALS['__wp_test_did_action'], $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_current_action']);
    }

    #[Test]
    public function wireAddsTheDocumentedHooks(): void
    {
        AdminKernel::init();
        FrontKernel::init();

        self::assertSame([10], $this->priorities('admin_menu'));
        self::assertSame([10], $this->priorities('admin_init'));
        self::assertSame([5], $this->priorities('init'), 'the front routes register on init, priority 5');
        self::assertSame([10], $this->priorities('template_redirect'));

        // handle() runs on the two entry actions only.
        $GLOBALS['__wp_test_current_action'] = 'init';

        try {
            AdminKernel::handle();
            self::fail('handle() ran on init');
        } catch (LogicException $logicException) {
            self::assertStringContainsString('runs on "admin_init" or "template_redirect", not on "init"', $logicException->getMessage());
        }
    }

    #[Test]
    public function noRequestIsBuiltBeforeInit(): void
    {
        // plugins_loaded: WordPress has not slashed the superglobals yet.
        AdminKernel::init();
        FrontKernel::init();

        self::assertInstanceOf(AdminRouteRegistrar::class, AdminKernel::get(AdminRouteRegistrar::class), 'the boot built no Request: the factory refuses one before init');
        self::assertInstanceOf(PublicRouteRegistrar::class, FrontKernel::get(PublicRouteRegistrar::class));

        $this->expectException(LogicException::class);
        (new WpRequestFactory())->fromGlobals(WpSurface::Front);
    }

    /**
     * @return list<int>
     */
    private function priorities(string $hook): array
    {
        return array_map(static fn (array $registered): int => $registered['priority'], $GLOBALS['__wp_test_actions'][$hook] ?? []);
    }
}
