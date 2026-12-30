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

use PHPUnit\Framework\Attributes\Test;

/**
 * WP-010, rule 28: a recurring command that goes to the queue of Action
 * Scheduler has one run at a time.
 *
 * @internal
 */
final class QueuedRecurringRunTest extends QueuedRunTestCase
{
    #[Test]
    public function theNextRunWaitsForTheOneInTheQueueAndForTheOneThatRuns(): void
    {
        $this->process('tick');
        self::assertCount(1, $this->waiting());
        self::assertLessThanOrEqual(time() + 86_400, $this->until(), 'also a copy of the site has it for no longer');

        self::assertStringContainsString('was skipped', $this->process('tick'));
        self::assertCount(1, $this->waiting());

        $worker = $this->start('work');
        self::assertCount(0, $this->waiting());
        self::assertStringContainsString('was skipped', $this->process('tick'), 'it runs in another process');
        self::assertCount(0, $this->waiting());
        $this->process('work');
        self::assertCount(1, $this->started(), 'a second worker finds nothing');

        $this->finish($worker);
        self::assertStringNotContainsString('was skipped', $this->process('tick'));
        self::assertCount(1, $this->waiting());
    }

    #[Test]
    public function aWorkerThatIsKilledKeepsTheTurnUntilItsWorkEndsInAnother(): void
    {
        $this->process('tick');
        $this->kill($this->start('work'));
        self::assertStringContainsString('was skipped', $this->process('tick'), 'nobody knows that it died');

        $this->endsIn(5);
        $this->timePasses();
        self::assertCount(1, $this->waiting(), 'the lost delivery is tried again');
        self::assertGreaterThan(time() + 3600, $this->until(), 'and its turn has the time for it');
        self::assertStringContainsString('was skipped', $this->process('tick'));

        $this->finish($this->start('work'));
        self::assertStringNotContainsString('was skipped', $this->process('tick'));
        self::assertCount(1, $this->waiting());
    }

    #[Test]
    public function workThatIsLostForGoodGivesTheTurnBack(): void
    {
        $this->process('tick');
        $this->kill($this->start('work'));
        $this->timePasses();
        $this->kill($this->start('work'));
        self::assertStringContainsString('was skipped', $this->process('tick'));

        $this->timePasses();

        self::assertSame('1', $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM ' . $GLOBALS['wpdb']->prefix . self::TABLE));
        self::assertStringNotContainsString('was skipped', $this->process('tick'));
        self::assertCount(1, $this->waiting());
    }

    #[Test]
    public function aPersonDoesNotRepeatAFailureBesideTheNextRun(): void
    {
        global $wpdb;

        $this->process('tick');
        $this->kill($this->start('work'));
        $this->timePasses();
        $this->kill($this->start('work'));
        $this->timePasses();
        $failures = static fn (): array => $wpdb->get_col('SELECT id FROM ' . $wpdb->prefix . self::TABLE);
        [$id] = $failures();

        $this->process('tick');
        $started = \count($this->started());
        $repeated = $this->process('repeat');

        self::assertStringContainsString('is already running, and was not repeated', (string) preg_replace('/\s+/', ' ', $repeated));
        self::assertStringContainsString("The code of {$id} is 3.", $repeated);
        self::assertSame([$id], $failures());
        self::assertCount($started, $this->started());

        $this->finish($this->start('work'));
        $person = $this->start('repeat');
        self::assertStringContainsString('was skipped', $this->process('tick'), 'the schedule waits for the person too');

        $this->finish($person);
        self::assertStringContainsString("The code of {$id} is 0.", $this->written($person));
        self::assertSame([], $failures());
        self::assertStringNotContainsString('was skipped', $this->process('tick'));
    }

    #[Test]
    public function aTurnPastItsTimeEndsAndALateDeliveryDoesNotEndTheNext(): void
    {
        global $wpdb;

        $this->process('tick');
        // Nobody read the queue for a day.
        $this->endsIn(-1);
        self::assertStringContainsString('ended by its time', $this->process('tick'));
        self::assertCount(2, $this->waiting());

        $late = $this->waiting()[0];
        self::assertSame(1, $wpdb->update($wpdb->actionscheduler_actions, ['status' => 'paused'], ['action_id' => $this->waiting()[1]]));
        $this->finish($this->start('work'));
        self::assertNotContains($late, $this->waiting());

        self::assertStringContainsString('was skipped', $this->process('tick'), 'the second one still waits');
    }

    /**
     * In the order in which they were sent: two of the same second have the same date.
     *
     * @return list<int>
     */
    private function waiting(): array
    {
        $actions = self::actions('pending', self::COMPONENT);
        sort($actions);

        return $actions;
    }

    /** The failure period of Action Scheduler passes, and its cleaner runs. */
    private function timePasses(): void
    {
        global $wpdb;

        $wpdb->update($wpdb->actionscheduler_actions, ['last_attempt_gmt' => '2000-01-01 00:00:00', 'last_attempt_local' => '2000-01-01 00:00:00'], ['status' => 'in-progress']);
        $this->process('clean');
    }
}
