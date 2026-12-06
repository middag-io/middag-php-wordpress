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

use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Tests\Integration\Bus\Fixture\QueueFixtureKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * WP-010, rule 6, with Action Scheduler loaded: the boot attaches the task,
 * the three redelivery hooks and the reconcile.
 *
 * @internal
 */
#[CoversClass(WpMessengerHooks::class)]
final class WpMessengerHooksIntegrationTest extends MessengerIntegrationTestCase
{
    #[Test]
    public function attachesTheTaskAndTheRedeliveryHooks(): void
    {
        $before = [];
        foreach ($this->hooks() as $hook) {
            $before[$hook] = $this->callbacks($hook);
        }

        $this->bootProduct();

        foreach ($this->hooks() as $hook) {
            self::assertSame($before[$hook] + 1, $this->callbacks($hook), $hook);
        }
    }

    /**
     * @return list<string>
     */
    private function hooks(): array
    {
        return [
            WpMessengerHooks::hookFor(QueueFixtureKernel::COMPONENT),
            'action_scheduler_failed_execution',
            'action_scheduler_unexpected_shutdown',
            'action_scheduler_failed_action',
            'action_scheduler_before_process_queue',
        ];
    }

    private function callbacks(string $hook): int
    {
        $wpHook = $GLOBALS['wp_filter'][$hook] ?? null;

        return $wpHook === null ? 0 : \count(array_merge(...array_values($wpHook->callbacks)));
    }
}
