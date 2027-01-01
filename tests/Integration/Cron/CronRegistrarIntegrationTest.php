<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Cron;

use Middag\WordPress\Cron\CronEventMemory;
use Middag\WordPress\Cron\CronRegistrar;
use Middag\WordPress\Cron\Enum\CronInterval;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Tests\Integration\Translation\WpTranslatorIntegrationTest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Cron schedules and events registered in the real WP-Cron option.
 *
 * @internal
 */
final class CronRegistrarIntegrationTest extends TestCase
{
    private const string COMPONENT = 'middaglib_it';

    private const string HOOK = 'middaglib_it_cron_sync';

    private CronRegistrar $registrar;

    protected function setUp(): void
    {
        parent::setUp();
        WpTranslatorIntegrationTest::loadTextDomain();

        $this->registrar = new CronRegistrar(
            new WpComponentContext(self::COMPONENT, '1.0.0'),
            WpTranslatorIntegrationTest::translator(),
            new NullLogger(),
        );
        $this->registrar->addEvent(self::HOOK, CronInterval::FiveMinutes, static function (): void {});
    }

    protected function tearDown(): void
    {
        $this->registrar->unregister();
        delete_option(self::COMPONENT . CronEventMemory::OPTION_SUFFIX);
        remove_filter('cron_schedules', [$this->registrar, 'registerIntervals']);
        remove_all_actions(self::HOOK);
        unload_textdomain(WpTranslatorIntegrationTest::DOMAIN);
        parent::tearDown();
    }

    #[Test]
    public function registerAddsTheComponentSchedulesWithTranslatedLabels(): void
    {
        $this->registrar->register();

        $schedules = wp_get_schedules();
        $key = CronInterval::FiveMinutes->scheduleKey(self::COMPONENT);

        self::assertSame(300, $schedules[$key]['interval'] ?? null);
        self::assertSame('A cada 5 minutos', $schedules[$key]['display'] ?? null);
        self::assertArrayHasKey('hourly', $schedules, 'Core schedules stay registered.');
    }

    #[Test]
    public function registerSchedulesTheRecurringEventOnce(): void
    {
        $this->registrar->register();
        $first = wp_next_scheduled(self::HOOK);

        self::assertIsInt($first);
        self::assertSame(CronInterval::FiveMinutes->scheduleKey(self::COMPONENT), wp_get_schedule(self::HOOK));
        self::assertNotFalse(has_action(self::HOOK));

        $this->registrar->register();
        self::assertSame($first, wp_next_scheduled(self::HOOK));
        self::assertCount(1, array_filter(
            _get_cron_array(),
            static fn (array $hooks): bool => isset($hooks[self::HOOK]),
        ));
    }

    #[Test]
    public function anIntervalChangedInTheCodeMovesTheInstalledEventOnce(): void
    {
        $this->registrar->register();

        $changed = new CronRegistrar(new WpComponentContext(self::COMPONENT, '1.1.0'), WpTranslatorIntegrationTest::translator(), new NullLogger());
        $changed->addEvent(self::HOOK, CronInterval::Hourly, static function (): void {});
        $changed->register();

        self::assertSame(CronInterval::Hourly->scheduleKey(self::COMPONENT), wp_get_schedule(self::HOOK));
        self::assertCount(1, array_filter(_get_cron_array(), static fn (array $hooks): bool => isset($hooks[self::HOOK])));
    }

    #[Test]
    public function aRecurrenceChangedOnTheSiteStays(): void
    {
        $this->registrar->register();
        wp_clear_scheduled_hook(self::HOOK);
        wp_schedule_event(time() + 60, 'weekly', self::HOOK);

        $changed = new CronRegistrar(new WpComponentContext(self::COMPONENT, '1.1.0'), WpTranslatorIntegrationTest::translator(), new NullLogger());
        $changed->addEvent(self::HOOK, CronInterval::Hourly, static function (): void {});
        $changed->register();

        self::assertSame('weekly', wp_get_schedule(self::HOOK));
    }

    #[Test]
    public function theUninstallRemovesTheEventAndTheMemory(): void
    {
        $this->registrar->register();

        (new CronEventMemory(self::COMPONENT))->removeEvents();

        self::assertFalse(wp_next_scheduled(self::HOOK));
        self::assertFalse(get_option(self::COMPONENT . CronEventMemory::OPTION_SUFFIX));
    }

    #[Test]
    public function unregisterRemovesTheScheduledEvent(): void
    {
        $this->registrar->register();
        $this->registrar->unregister();

        self::assertFalse(wp_next_scheduled(self::HOOK));
    }
}
