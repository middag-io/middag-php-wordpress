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

use LogicException;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Http\Routing\FrontEntryTestCase;
use Middag\WordPress\Tests\Runtime\Fixture\Front\OrdersController;
use Middag\WordPress\Tests\Runtime\Fixture\FrontKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * WP-011 "Serving product": the product kernel's `handle()` is the only
 * front dispatcher. The documented wiring registers the routes on `init` and
 * hooks `handle()` on `template_redirect`; `register()` adds no dispatcher.
 *
 * @internal
 */
#[CoversClass(WpKernel::class)]
final class KernelFrontEntryTest extends FrontEntryTestCase
{
    #[Test]
    public function theDocumentedFrontWiringRunsAMatchedRouteOnce(): void
    {
        $this->boot();

        self::assertCount(1, $GLOBALS['__wp_test_actions']['template_redirect'], 'register() adds no template_redirect hook.');

        $this->request('/hello');
        $this->templateRedirect();
        $this->templateRedirect();

        self::assertSame(['hello'], OrdersController::$ran, 'The matched front route runs once.');
    }

    #[Test]
    public function handleFollowsTheCurrentAction(): void
    {
        $this->boot();
        $this->request('/hello');

        // The admin early entry acts only on admin.php with a page slug the
        // product registered: here neither.
        $GLOBALS['__wp_test_current_action'] = 'admin_init';
        $GLOBALS['pagenow'] = 'admin-post.php';

        try {
            FrontKernel::handle();
        } finally {
            unset($GLOBALS['pagenow']);
        }

        // Any other action, or none, reaches no registrar.
        foreach (['init', false] as $action) {
            $GLOBALS['__wp_test_current_action'] = $action;

            try {
                FrontKernel::handle();
                self::fail('handle() outside its two actions must throw.');
            } catch (LogicException $logicException) {
                self::assertStringContainsString('::handle() runs on "admin_init" or "template_redirect"', $logicException->getMessage());
            }
        }

        self::assertSame([], OrdersController::$ran);

        // The front entry dispatches the matched route on template_redirect.
        $this->templateRedirect();
        self::assertSame(['hello'], OrdersController::$ran);
    }
}
