<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Bus;

use Middag\WordPress\Bus\WpUserContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * Work that no user asked for resolves no user, in a real WordPress with
 * Action Scheduler.
 *
 * Action Scheduler's async runner reaches the site by a loopback request that
 * carries the cookies of whoever triggered it, so WordPress authenticates that
 * user in the runner. A message dispatched there would otherwise be stamped with
 * that person's id and later handled as them.
 *
 * @internal
 */
#[CoversClass(WpUserContext::class)]
final class WpUserContextSystemRunTest extends MessengerIntegrationTestCase
{
    private const string PROBE_HOOK = 'middag_user_context_probe';

    /** @var list<null|int> */
    private array $seen = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seen = [];
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        remove_all_filters('wp_doing_cron');
        remove_all_filters('wp_doing_ajax');
        unset($_REQUEST['action']);
        parent::tearDown();
    }

    #[Test]
    public function aUserRequestResolvesItsUser(): void
    {
        self::assertSame(1, (new WpUserContext())->getCurrentUserId());
    }

    #[Test]
    public function anActionSchedulerActionResolvesNoUser(): void
    {
        add_action(self::PROBE_HOOK, $this->probe(...));
        $actionId = as_enqueue_async_action(self::PROBE_HOOK, [], self::GROUP);

        self::runAction($actionId);

        self::assertSame([null], $this->seen, 'the action ran and resolved no user');
        self::assertSame(1, (new WpUserContext())->getCurrentUserId(), 'the request resolves its user again after the action');
    }

    #[Test]
    public function theAsyncRunnerRequestResolvesNoUser(): void
    {
        remove_all_actions('action_scheduler_run_queue');
        add_action('action_scheduler_run_queue', $this->probe(...));

        // What ActionScheduler_AsyncRequest_QueueRunner::handle() does in the loopback request.
        do_action('action_scheduler_run_queue', 'Async Request');

        self::assertSame([null], $this->seen);
    }

    #[Test]
    public function theAsyncRunnerLoopbackResolvesNoUserOutsideTheRunner(): void
    {
        // admin-ajax.php?action=as_async_request_queue_runner: init, admin_init and shutdown run outside the runner hook.
        add_filter('wp_doing_ajax', '__return_true');
        $_REQUEST['action'] = 'as_async_request_queue_runner';

        self::assertNull((new WpUserContext())->getCurrentUserId());
    }

    #[Test]
    public function aWpCronRunResolvesNoUser(): void
    {
        add_filter('wp_doing_cron', '__return_true');

        self::assertNull((new WpUserContext())->getCurrentUserId());
    }

    private function probe(): void
    {
        $this->seen[] = (new WpUserContext())->getCurrentUserId();
    }
}
