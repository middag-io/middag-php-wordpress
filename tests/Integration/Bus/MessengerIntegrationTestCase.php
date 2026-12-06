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

use ActionScheduler;
use ActionScheduler_QueueRunner;
use Middag\Framework\Bus\Conformance\ConformanceCommandHandler;
use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Support\ActionSchedulerSupport;
use Middag\WordPress\Tests\Integration\Bus\Fixture\QueueFixtureKernel;
use Middag\WordPress\Tests\Integration\Bus\Fixture\UserProbeHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use WP_Hook;

/**
 * A real WordPress with Action Scheduler loaded (the must-use loader that
 * bin/wp-integration-setup.sh writes), and the queue product activated and
 * booted. Each test starts with no action of the product's group, no WP-Cron
 * event of its hooks, a fresh failure table and the hooks of WordPress as
 * they were.
 *
 * @internal
 */
abstract class MessengerIntegrationTestCase extends TestCase
{
    protected const string GROUP = QueueFixtureKernel::COMPONENT;

    /** @var array<string, WP_Hook> */
    private array $filters = [];

    protected function setUp(): void
    {
        self::assertTrue(class_exists(ActionScheduler::class, false) && ActionScheduler::is_initialized(), 'Action Scheduler is loaded by the must-use loader of bin/wp-integration-setup.sh');

        $this->filters = array_map(static fn (WP_Hook $hook): WP_Hook => clone $hook, $GLOBALS['wp_filter']);
        WpKernel::resetAll();
        self::resetQueue(self::GROUP);
        $GLOBALS['wpdb']->query('DROP TABLE IF EXISTS ' . $GLOBALS['wpdb']->prefix . QueueFixtureKernel::FAILURE_TABLE);
        delete_option('queue_it_schema_version');
        ConformanceCommandHandler::reset();
        UserProbeHandler::$runs = [];
        wp_set_current_user(0);
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        self::resetQueue(self::GROUP);
        $GLOBALS['wp_filter'] = $this->filters;
        wp_set_current_user(0);
    }

    /**
     * A new request where the product does not run: no kernel, and the hooks
     * of WordPress as they were before the test.
     */
    protected function forgetTheProduct(): void
    {
        WpKernel::resetAll();
        $GLOBALS['wp_filter'] = array_map(static fn (WP_Hook $hook): WP_Hook => clone $hook, $this->filters);
    }

    protected function bootProduct(): void
    {
        QueueFixtureKernel::activate();
        QueueFixtureKernel::init();
        QueueFixtureKernel::container();
    }

    protected function bus(): MessageBusInterface
    {
        $bus = QueueFixtureKernel::get('messenger.bus.default');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus;
    }

    /**
     * @return list<int>
     */
    protected static function actions(string $status = 'pending', string $group = self::GROUP): array
    {
        return array_values(array_map(intval(...), as_get_scheduled_actions(['group' => $group, 'status' => $status, 'per_page' => 100, 'orderby' => 'date', 'order' => 'ASC'], 'ids')));
    }

    /**
     * @return array<string, mixed>
     */
    protected static function argumentOf(int $actionId): array
    {
        $args = ActionScheduler::store()->fetch_action((string) $actionId)->get_args();

        return array_values($args)[0];
    }

    protected static function runAction(int $actionId): void
    {
        ActionScheduler_QueueRunner::instance()->process_action($actionId, 'integration');
    }

    /**
     * Deletes every action of the group and every WP-Cron event of its hooks.
     */
    protected static function resetQueue(string $group): void
    {
        foreach (['pending', 'failed', 'complete', 'canceled', 'in-progress'] as $status) {
            foreach (self::actions($status, $group) as $id) {
                ActionScheduler::store()->delete_action((string) $id);
            }
        }

        // A claim for redelivery has a status the post store of a hybrid store refuses to query.
        foreach (ActionSchedulerSupport::staleClaimIds(WpMessengerHooks::hookFor($group), $group, time() + 86400, 100) as $id) {
            ActionScheduler::store()->delete_action((string) $id);
        }

        foreach (_get_cron_array() as $hooks) {
            foreach (array_keys($hooks) as $hook) {
                if (str_starts_with((string) $hook, $group . '_')) {
                    wp_unschedule_hook((string) $hook);
                }
            }
        }

        wp_unschedule_hook(WpMessengerHooks::hookFor($group));
    }

    /**
     * What `wp-cron.php` does for one due event: removes it, then runs the hook.
     *
     * @param list<mixed> $args
     */
    protected static function runCronEvent(int $timestamp, string $hook, array $args): void
    {
        wp_unschedule_event($timestamp, $hook, $args);
        do_action_ref_array($hook, $args);
    }

    /**
     * The pending WP-Cron events of a hook.
     *
     * @return list<array{timestamp: int, args: list<mixed>}>
     */
    protected static function cronEvents(string $hook): array
    {
        $events = [];

        foreach (_get_cron_array() as $timestamp => $hooks) {
            foreach ($hooks[$hook] ?? [] as $event) {
                $events[] = ['timestamp' => (int) $timestamp, 'args' => array_values($event['args'])];
            }
        }

        return $events;
    }
}
