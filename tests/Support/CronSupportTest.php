<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Support;

use Middag\WordPress\Support\CronSupport;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class CronSupportTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_next_scheduled'] = [];
        $GLOBALS['__wp_test_recurring_events'] = [];
        $GLOBALS['__wp_test_unscheduled_events'] = [];
        $GLOBALS['__wp_test_scheduled_events'] = [];
    }

    protected function tearDown(): void
    {
        unset(
            $GLOBALS['__wp_test_next_scheduled'],
            $GLOBALS['__wp_test_recurring_events'],
            $GLOBALS['__wp_test_unscheduled_events'],
            $GLOBALS['__wp_test_scheduled_events'],
        );
    }

    #[Test]
    public function anAnswerOfWhoKeepsTheEventsElsewhereIsLeftAsItIs(): void
    {
        self::assertNull(CronSupport::beforeAWrite());
        self::assertFalse(CronSupport::beforeAWrite(false));
        self::assertTrue(CronSupport::beforeAWrite(true));
    }

    #[Test]
    public function nextScheduledReturnsFalseWhenHookIsNotScheduled(): void
    {
        self::assertFalse(CronSupport::nextScheduled('middag_unscheduled'));
    }

    #[Test]
    public function nextScheduledReturnsTheStoredTimestamp(): void
    {
        $GLOBALS['__wp_test_next_scheduled']['middag_cron'] = 1_700_000_000;

        self::assertSame(1_700_000_000, CronSupport::nextScheduled('middag_cron'));
    }

    #[Test]
    public function scheduleEventDelegatesToWordPress(): void
    {
        $result = CronSupport::scheduleEvent(1_700_000_000, 'middag_hourly', 'middag_cron');

        self::assertTrue($result);
        $recorded = $GLOBALS['__wp_test_recurring_events'][0] ?? null;
        self::assertNotNull($recorded, 'the event was not scheduled');
        self::assertSame(1_700_000_000, $recorded['timestamp']);
        self::assertSame('middag_hourly', $recorded['recurrence']);
        self::assertSame('middag_cron', $recorded['hook']);
    }

    #[Test]
    public function scheduleSingleEventDelegatesToWordPress(): void
    {
        $result = CronSupport::scheduleSingleEvent(1_700_000_000, 'middag_once', ['job' => 7]);

        self::assertTrue($result);
        $recorded = $GLOBALS['__wp_test_scheduled_events'][0] ?? null;
        self::assertNotNull($recorded, 'the single event was not scheduled');
        self::assertSame(1_700_000_000, $recorded['timestamp']);
        self::assertSame('middag_once', $recorded['hook']);
        self::assertSame(['job' => 7], $recorded['args']);
    }

    #[Test]
    public function unscheduleEventDelegatesToWordPress(): void
    {
        $result = CronSupport::unscheduleEvent(1_700_000_000, 'middag_cron');

        self::assertTrue($result);
        $recorded = $GLOBALS['__wp_test_unscheduled_events'][0] ?? null;
        self::assertNotNull($recorded, 'the event was not unscheduled');
        self::assertSame(1_700_000_000, $recorded['timestamp']);
        self::assertSame('middag_cron', $recorded['hook']);
    }
}
