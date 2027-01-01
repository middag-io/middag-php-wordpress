<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Bus;

use ActionScheduler_QueueRunner;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\WordPress\Bus\WpUserContext;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Tests the WpUserContext class.
 *
 * Uses the get_current_user_id() stub which reads from $GLOBALS['__wp_test_user_id'].
 *
 * @internal
 */
final class WpUserContextTest extends TestCase
{
    private WpUserContext $context;

    protected function setUp(): void
    {
        $this->context = new WpUserContext();
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_user_id'], $GLOBALS['__wp_test_doing_cron'], $GLOBALS['__wp_test_current_action'], $GLOBALS['__wp_test_doing_ajax'], $_REQUEST['action']);
    }

    // -------------------------------------------------------------------------
    // getCurrentUserId()
    // -------------------------------------------------------------------------

    #[Test]
    public function returnsUserIdWhenUserIsLoggedIn(): void
    {
        $GLOBALS['__wp_test_user_id'] = 42;

        $result = $this->context->getCurrentUserId();

        self::assertSame(42, $result);
    }

    #[Test]
    public function nobodyActsAsAnotherUserOnWordPress(): void
    {
        $GLOBALS['__wp_test_user_id'] = 7;

        self::assertNull((new WpUserContext())->getImpersonation());
    }

    #[Test]
    public function returnsNullWhenNoUserIsLoggedIn(): void
    {
        $GLOBALS['__wp_test_user_id'] = 0;

        $result = $this->context->getCurrentUserId();

        self::assertNull($result);
    }

    #[Test]
    public function returnsNullWhenGlobalNotSet(): void
    {
        unset($GLOBALS['__wp_test_user_id']);

        $result = $this->context->getCurrentUserId();

        self::assertNull($result);
    }

    #[Test]
    public function returnsIntTypeForPositiveUserId(): void
    {
        $GLOBALS['__wp_test_user_id'] = 1;

        $result = $this->context->getCurrentUserId();

        self::assertIsInt($result);
    }

    #[Test]
    public function returnsCorrectValueForVariousUserIds(): void
    {
        $GLOBALS['__wp_test_user_id'] = 1;
        self::assertSame(1, $this->context->getCurrentUserId());

        $GLOBALS['__wp_test_user_id'] = 999;
        self::assertSame(999, $this->context->getCurrentUserId());

        $GLOBALS['__wp_test_user_id'] = 100000;
        self::assertSame(100000, $this->context->getCurrentUserId());
    }

    // -------------------------------------------------------------------------
    // Work no user asked for: WP-Cron and Action Scheduler
    // -------------------------------------------------------------------------

    #[Test]
    public function returnsNullInAWpCronRunWhateverUserIsAuthenticated(): void
    {
        $GLOBALS['__wp_test_user_id'] = 42;
        $GLOBALS['__wp_test_doing_cron'] = true;

        self::assertNull($this->context->getCurrentUserId());
    }

    #[Test]
    public function returnsNullInTheActionSchedulerQueueRunner(): void
    {
        // The async runner is a loopback request with the cookies of whoever triggered it.
        $GLOBALS['__wp_test_user_id'] = 42;
        $GLOBALS['__wp_test_current_action'] = 'action_scheduler_run_queue';

        self::assertNull($this->context->getCurrentUserId());
    }

    #[Test]
    public function returnsNullInTheWholeActionSchedulerLoopbackRequest(): void
    {
        // init, admin_init and shutdown of the loopback run outside action_scheduler_run_queue.
        $GLOBALS['__wp_test_user_id'] = 42;
        $GLOBALS['__wp_test_doing_ajax'] = true;
        $_REQUEST['action'] = 'as_async_request_queue_runner';

        self::assertNull($this->context->getCurrentUserId());
    }

    #[Test]
    public function anotherAjaxRequestStillResolvesTheUser(): void
    {
        $GLOBALS['__wp_test_user_id'] = 42;
        $GLOBALS['__wp_test_doing_ajax'] = true;
        $_REQUEST['action'] = 'heartbeat';

        self::assertSame(42, $this->context->getCurrentUserId());
    }

    #[Test]
    public function theLoopbackActionOutsideAjaxStillResolvesTheUser(): void
    {
        $GLOBALS['__wp_test_user_id'] = 42;
        $_REQUEST['action'] = 'as_async_request_queue_runner';

        self::assertSame(42, $this->context->getCurrentUserId());
    }

    #[Test]
    public function returnsNullWhileAnActionSchedulerActionIsProcessed(): void
    {
        require_once __DIR__ . '/../stubs/action-scheduler-runner-stub.php';
        $GLOBALS['__wp_test_user_id'] = 42;
        $seen = 'not run';

        // Any runner: WP-CLI and the admin list table call process_action() with no hook around it.
        (new ActionScheduler_QueueRunner())->process_action(function () use (&$seen): void {
            $seen = $this->context->getCurrentUserId();
        });

        self::assertNull($seen);
        self::assertSame(42, $this->context->getCurrentUserId(), 'outside the action, the request resolves its user');
    }

    #[Test]
    public function anotherHookStillResolvesTheUser(): void
    {
        $GLOBALS['__wp_test_user_id'] = 42;
        $GLOBALS['__wp_test_current_action'] = 'init';

        self::assertSame(42, $this->context->getCurrentUserId());
    }

    // -------------------------------------------------------------------------
    // Interface compliance
    // -------------------------------------------------------------------------

    #[Test]
    public function implementsUserContextResolverInterface(): void
    {
        $reflection = new ReflectionClass(WpUserContext::class);
        $interfaces = $reflection->getInterfaceNames();

        self::assertContains(
            UserContextResolverInterface::class,
            $interfaces,
        );
    }

    #[Test]
    public function classIsFinal(): void
    {
        $reflection = new ReflectionClass(WpUserContext::class);

        self::assertTrue($reflection->isFinal());
    }
}
