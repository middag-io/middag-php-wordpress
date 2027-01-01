<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Bus;

use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Bus\WpRecurringScheduler;
use PHPUnit\Framework\Attributes\Test;

/**
 * WP-010, rule 28, on a site without Action Scheduler: each process runs the
 * `wp-cron.php` of WordPress, as a visit does.
 *
 * @internal
 */
final class QueuedRecurringRunOnWpCronTest extends QueuedRunTestCase
{
    protected const bool WITHOUT_ACTION_SCHEDULER = true;

    /** @var array<int, mixed> */
    private array $cron = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->cron = _get_cron_array();
    }

    protected function tearDown(): void
    {
        delete_transient('doing_cron');
        _set_cron_array($this->cron);
        parent::tearDown();
    }

    #[Test]
    public function twoVisitsAtTheTimeOfTheCommandSendItOnce(): void
    {
        $this->process('tick');
        $this->finishTheQueue();
        self::assertCount(0, $this->waiting());

        $this->isDue('tick');
        $outputs = $this->visits(2);

        self::assertCount(1, array_filter($outputs, static fn (string $output): bool => str_contains($output, 'was skipped')), 'both had the event: ' . implode("\n", $outputs));
        self::assertCount(1, $this->waiting());
    }

    #[Test]
    public function twoVisitsWithTheSameMessageRunItOnce(): void
    {
        $this->process('tick');
        $this->isDue('message');
        $visits = $this->startVisits(2);
        $this->oneEnds($visits);
        self::assertCount(1, $this->started(), 'the one that came second left it alone');
        self::assertStringContainsString('was skipped', $this->process('tick'));

        array_map($this->finish(...), $visits);
        self::assertStringNotContainsString('was skipped', $this->process('tick'));
        self::assertCount(1, $this->waiting());
    }

    /** WordPress itself writes the events before it runs one, from what it read at the start. */
    #[Test]
    public function aVisitThatReadTheEventsBeforeDoesNotTakeAwayWhatCameAfter(): void
    {
        $this->process('tick');
        $this->finishTheQueue();
        $this->isDue('tick');
        array_map(unlink(...), glob($this->directory . '/{gun,ready-*}', GLOB_BRACE) ?: []);
        $visit = $this->open('cron');
        $this->areReady(1);

        $this->freshCron();
        self::assertTrue(wp_schedule_single_event(time() + 900, WpMessengerHooks::hookFor(self::COMPONENT), [['id' => 'another']]));
        touch($this->directory . '/gun');
        $this->ends($visit);

        self::assertCount(2, $this->waiting(), 'what came after, and what the visit sent');
        self::assertContains('another', $this->waiting());
    }

    /** None of the events here is of the plugin, and WordPress alone writes them. */
    #[Test]
    public function longWorkOfAnotherPluginLeavesTheEventsThatOthersChangedMeanwhile(): void
    {
        _set_cron_array([]);
        wp_schedule_single_event(time() - 60, 'other_plugin_long');
        wp_schedule_single_event(time() - 30, 'other_plugin_short');
        wp_schedule_event(time() - 20, 'daily', 'other_plugin_daily');
        wp_schedule_single_event(time() + 900, 'other_plugin_removed');
        touch($this->directory . '/gun');
        $visit = $this->start('cron');

        $this->freshCron();
        self::assertTrue(wp_schedule_single_event(time() + 900, 'other_plugin_added'));
        self::assertSame(1, wp_clear_scheduled_hook('other_plugin_removed'));
        $this->finish($visit);

        $hooks = array_merge(...array_map(array_keys(...), array_values($this->freshCron())));
        self::assertContains('other_plugin_added', $hooks);
        self::assertNotContains('other_plugin_removed', $hooks);
        self::assertNotContains('other_plugin_long', $hooks);
        self::assertNotContains('other_plugin_short', $hooks);
        self::assertSame(1, array_count_values($hooks)['other_plugin_daily'] ?? 0, 'the one that repeats waits for tomorrow, once');
        self::assertGreaterThan(time(), wp_next_scheduled('other_plugin_daily'));
    }

    #[Test]
    public function longWorkDoesNotLoseWhatAnotherVisitScheduledMeanwhile(): void
    {
        $this->process('tick');
        $worker = $this->startVisitAtWork();
        $this->freshCron();
        self::assertTrue(wp_schedule_single_event(time() + 900, WpMessengerHooks::hookFor(self::COMPONENT), [['id' => 'another']]));

        $this->finish($worker);

        self::assertSame(['another'], $this->waiting());
    }

    #[Test]
    public function aLeaseThatComesWhileTheWorkGoesLeavesItAloneAndStays(): void
    {
        $this->process('tick');
        $worker = $this->startVisitAtWork();

        $this->aMinutePasses();
        $this->isDue('message');
        $this->visits(1);
        self::assertCount(1, $this->started());
        self::assertCount(1, $this->waiting(), 'if the first one dies, the message is still there');

        $this->finish($worker);
        self::assertCount(0, $this->waiting(), 'and it goes with the work');
    }

    #[Test]
    public function aVisitThatIsKilledKeepsTheTurnUntilItsWorkEndsInAnother(): void
    {
        $this->process('tick');
        $this->kill($this->startVisitAtWork());
        self::assertStringContainsString('was skipped', $this->process('tick'));

        $this->endsIn(5);
        $this->aMinutePasses();
        $second = $this->startVisitAtWork();
        self::assertGreaterThan(time() + 3600, $this->until());
        self::assertStringContainsString('was skipped', $this->process('tick'));

        $this->finish($second);
        self::assertStringNotContainsString('was skipped', $this->process('tick'));
        self::assertCount(1, $this->waiting());
    }

    #[Test]
    public function aTurnPastItsTimeEnds(): void
    {
        $this->process('tick');
        self::assertCount(1, $this->waiting());
        $this->endsIn(-1);

        self::assertStringContainsString('ended by its time', $this->process('tick'));
        self::assertCount(2, $this->waiting());
        self::assertStringContainsString('was skipped', $this->process('tick'));
    }

    /**
     * The ids of the messages that wait, each with its lease or without it.
     *
     * @return list<string>
     */
    private function waiting(): array
    {
        $ids = [];

        foreach ($this->freshCron() as $hooks) {
            foreach ($hooks[WpMessengerHooks::hookFor(self::COMPONENT)] ?? [] as $event) {
                $ids[] = (string) $event['args'][0]['id'];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return array<int, array<string, array<string, array{args: list<mixed>}>>>
     */
    private function freshCron(): array
    {
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('cron', 'options');

        return _get_cron_array();
    }

    /**
     * @param list<resource> $visits
     */
    private function oneEnds(array $visits): void
    {
        for ($i = 0; $i < 600; ++$i) {
            if (\in_array(false, array_map(static fn ($visit): bool => proc_get_status($visit)['running'], $visits), true) && $this->started() !== []) {
                return;
            }

            usleep(20_000);
            clearstatcache();
        }

        self::fail('Both visits are still running, or none began.');
    }

    /** The time of the events of the plugin comes: of its command, or of its messages. */
    private function isDue(string $what): void
    {
        $cron = [];

        foreach ($this->freshCron() as $timestamp => $hooks) {
            foreach ($hooks as $hook => $events) {
                $isMessage = $hook === WpMessengerHooks::hookFor(self::COMPONENT);
                $isTick = !$isMessage && str_starts_with($hook, self::COMPONENT . WpRecurringScheduler::INFIX) && !str_ends_with($hook, WpRecurringScheduler::RECONCILE);
                $at = match (true) {
                    $what === 'message' && $isMessage, $what === 'tick' && $isTick => time() - 5,
                    $isMessage => $timestamp,
                    // WordPress has events of its own, which are not of this test.
                    default => max($timestamp, time() + 3600),
                };
                $cron[$at][$hook] = ($cron[$at][$hook] ?? []) + $events;
            }
        }

        ksort($cron);
        _set_cron_array($cron);
    }

    /** `wp-cron.php` refuses a second one for a minute. */
    private function aMinutePasses(): void
    {
        wp_cache_delete('alloptions', 'options');
        delete_transient('doing_cron');
    }

    /**
     * That many visits at the same moment: each has read the events before any runs one.
     *
     * @return list<resource>
     */
    private function startVisits(int $count): array
    {
        array_map(unlink(...), glob($this->directory . '/{gun,ready-*}', GLOB_BRACE) ?: []);
        $visits = [];

        for ($i = 0; $i < $count; ++$i) {
            $visits[] = $this->open('cron');
        }

        $this->areReady($count);
        touch($this->directory . '/gun');

        return $visits;
    }

    private function areReady(int $count): void
    {
        for ($i = 0; $i < 600 && \count(glob($this->directory . '/ready-*') ?: []) < $count; ++$i) {
            usleep(20_000);
        }

        self::assertCount($count, glob($this->directory . '/ready-*') ?: []);
    }

    /**
     * @return list<string> what each one wrote
     */
    private function visits(int $count): array
    {
        $visits = $this->startVisits($count);
        array_map($this->ends(...), $visits);

        return array_map($this->written(...), $visits);
    }

    /**
     * A visit in the middle of the work of a message.
     *
     * @return resource
     */
    private function startVisitAtWork()
    {
        $this->isDue('message');
        touch($this->directory . '/gun');

        return $this->start('cron');
    }

    private function finishTheQueue(): void
    {
        touch($this->directory . '/go');
        $this->isDue('message');
        $this->visits(1);
        unlink($this->directory . '/go');
        array_map(unlink(...), $this->started());
        $this->aMinutePasses();
    }
}
