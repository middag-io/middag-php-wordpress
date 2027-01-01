<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Support;

use Closure;
use Middag\WordPress\Support\CronSupport;
use Middag\WordPress\Tests\Integration\EndsAConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * WordPress keeps the events of every plugin in one option. Each change that it
 * makes starts from what is there now, and not from what this process read long
 * ago. No event here is of the library.
 *
 * @internal
 */
final class EventsOfOtherPluginsTest extends TestCase
{
    use EndsAConnection;

    private const int LATER = 2_000_000_000;

    /** @var array<int, mixed> */
    private array $cron = [];

    /** @var array<string, mixed> */
    private array $filters = [];

    private ?bool $external = null;

    private wpdb $process;

    protected function setUp(): void
    {
        $this->cron = _get_cron_array();
        $this->external = wp_using_ext_object_cache();
        $this->process = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);

        foreach (['pre_schedule_event', 'pre_reschedule_event', 'pre_unschedule_event', 'pre_clear_scheduled_hook', 'pre_unschedule_hook'] as $filter) {
            $this->filters[$filter] = $GLOBALS['wp_filter'][$filter] ?? null;
            unset($GLOBALS['wp_filter'][$filter]);
        }

        CronSupport::readBeforeEachWrite();
        _set_cron_array([
            self::LATER => ['other_removed' => self::event(), 'other_mine' => self::event()],
            self::LATER + 1 => ['other_mine' => self::event()],
            self::LATER + 2 => ['other_daily' => self::event('daily')],
        ]);
        self::assertNotFalse(wp_next_scheduled('other_removed'), 'this process read the events');
    }

    protected function tearDown(): void
    {
        foreach ($this->filters as $filter => $before) {
            if ($before === null) {
                unset($GLOBALS['wp_filter'][$filter]);
            } else {
                $GLOBALS['wp_filter'][$filter] = $before;
            }
        }

        wp_using_ext_object_cache($this->external === true);
        wp_cache_delete('alloptions', 'options');
        _set_cron_array($this->cron);
        self::endConnection($this->process);
    }

    /**
     * @param Closure(): mixed   $change
     * @param array<string, int> $expected how many events each hook has after it
     */
    #[Test]
    #[DataProvider('changes')]
    public function aChangeKeepsWhatAnotherProcessAddedAndRemoved(Closure $change, mixed $answer, array $expected, bool $persistent): void
    {
        wp_using_ext_object_cache($persistent);
        $this->anotherProcessChangesTheEvents();

        self::assertSame($answer, $change());
        self::assertEquals($expected, $this->eventsInTheTable());
        wp_cache_delete('alloptions', 'options');
        self::assertEquals($expected, self::byHook(_get_cron_array()), 'and this process says the same');
    }

    /**
     * @return iterable<string, array{Closure(): mixed, mixed, array<string, int>, bool}>
     */
    public static function changes(): iterable
    {
        foreach (['its own cache' => false, 'a persistent cache' => true] as $cache => $persistent) {
            yield "schedule one, {$cache}" => [static fn (): mixed => wp_schedule_single_event(self::LATER, 'other_new'), true, ['other_mine' => 2, 'other_daily' => 1, 'other_added' => 1, 'other_new' => 1], $persistent];

            yield "schedule one that repeats, {$cache}" => [static fn (): mixed => wp_schedule_event(self::LATER, 'daily', 'other_new'), true, ['other_mine' => 2, 'other_daily' => 1, 'other_added' => 1, 'other_new' => 1], $persistent];

            yield "the next time of one that repeats, {$cache}" => [static fn (): mixed => wp_reschedule_event(self::LATER + 2, 'daily', 'other_daily'), true, ['other_mine' => 2, 'other_daily' => 2, 'other_added' => 1], $persistent];

            yield "take one away, {$cache}" => [static fn (): mixed => wp_unschedule_event(self::LATER, 'other_mine'), true, ['other_mine' => 1, 'other_daily' => 1, 'other_added' => 1], $persistent];

            yield "clear a hook, {$cache}" => [static fn (): mixed => wp_clear_scheduled_hook('other_mine'), 2, ['other_daily' => 1, 'other_added' => 1], $persistent];

            yield "clear a hook that only the other process used, {$cache}" => [static fn (): mixed => wp_clear_scheduled_hook('other_added'), 1, ['other_mine' => 2, 'other_daily' => 1], $persistent];

            yield "clear a hook that the other process cleared, {$cache}" => [static fn (): mixed => wp_clear_scheduled_hook('other_removed'), 0, ['other_mine' => 2, 'other_daily' => 1, 'other_added' => 1], $persistent];

            yield "take a whole hook away, {$cache}" => [static fn (): mixed => wp_unschedule_hook('other_mine'), 2, ['other_daily' => 1, 'other_added' => 1], $persistent];
        }
    }

    /** In the cache of the process, the other options stay as the page read them. */
    #[Test]
    public function onlyTheEventsAreReadAgain(): void
    {
        wp_using_ext_object_cache(false);
        $options = wp_load_alloptions();
        $this->anotherProcessChangesTheEvents();
        $queries = $GLOBALS['wpdb']->num_queries;

        CronSupport::forgetWhatWasRead();
        self::assertSame(self::LATER, wp_next_scheduled('other_added'));

        self::assertSame($queries + 1, $GLOBALS['wpdb']->num_queries);
        self::assertStringEndsWith("WHERE option_name = 'cron'", $GLOBALS['wpdb']->last_query);
        self::assertSame(array_diff_key($options, ['cron' => 1]), array_diff_key(wp_load_alloptions(), ['cron' => 1]));
    }

    /** The cache of every process does not receive what this one read long ago. */
    #[Test]
    public function aPersistentCacheNeverReceivesOldOptions(): void
    {
        wp_using_ext_object_cache(true);
        wp_load_alloptions();

        CronSupport::forgetWhatWasRead();

        self::assertFalse(wp_cache_get('alloptions', 'options'));
    }

    /** Somebody else keeps the events, and answered: nothing is read for it. */
    #[Test]
    public function theAnswerOfAnotherPluginCostsNoReading(): void
    {
        add_filter('pre_schedule_event', static fn (): bool => true, 100);
        $queries = $GLOBALS['wpdb']->num_queries;

        self::assertTrue(wp_schedule_single_event(self::LATER, 'other_new'));
        self::assertSame($queries, $GLOBALS['wpdb']->num_queries);
        self::assertArrayNotHasKey('other_new', $this->eventsInTheTable());
    }

    /**
     * @param array<int, array<string, array<string, mixed>>> $events
     *
     * @return array<string, int>
     */
    public static function byHook(array $events): array
    {
        $count = [];

        foreach ($events as $hooks) {
            foreach ($hooks as $hook => $each) {
                $count[$hook] = ($count[$hook] ?? 0) + \count($each);
            }
        }

        return $count;
    }

    private function anotherProcessChangesTheEvents(): void
    {
        $events = $this->read();
        unset($events[self::LATER]['other_removed']);
        $events[self::LATER]['other_added'] = self::event();
        self::assertSame(1, $this->process->update($GLOBALS['wpdb']->options, ['option_value' => serialize($events)], ['option_name' => 'cron']));
    }

    /**
     * @return array<string, int>
     */
    private function eventsInTheTable(): array
    {
        $events = $this->read();
        unset($events['version']);

        return self::byHook($events);
    }

    /**
     * @return array<int|string, mixed>
     */
    private function read(): array
    {
        return unserialize((string) $this->process->get_var("SELECT option_value FROM {$GLOBALS['wpdb']->options} WHERE option_name = 'cron'"), ['allowed_classes' => false]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function event(false|string $schedule = false): array
    {
        return [md5(serialize([])) => ['schedule' => $schedule, 'args' => []] + ($schedule === false ? [] : ['interval' => DAY_IN_SECONDS])];
    }
}
