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

use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Http\Session\WpSessionGarbageCollector;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Database\Schema\FakeSchemaWpdb;
use Middag\WordPress\Tests\Runtime\Fixture\LifecycleKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The lifecycle entries of a fixture product: plain objects only, never a boot.
 *
 * @internal
 */
#[CoversClass(WpKernel::class)]
final class FixturePluginLifecycleTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../stubs/wp-schema-stubs.php';

        $GLOBALS['__wp_test_options'] = ['lifecycle_rewrite_fingerprint' => 'abc', 'rewrite_rules' => ['x' => 'y']];
        $GLOBALS['__wp_test_dbdelta'] = [];
        $GLOBALS['__wp_test_recurring_events'] = [];
        $GLOBALS['__wp_test_cleared_hooks'] = [];
        $GLOBALS['__wp_test_unscheduled_hooks'] = [];
        unset($GLOBALS['__wp_test_next_scheduled']);
        $GLOBALS['wpdb'] = new FakeSchemaWpdb();
        LifecycleKernel::$calls = [];
        LifecycleKernel::$schemaVersion = 0;
        WpKernel::resetAll();
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        unset($GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_option_autoload'], $GLOBALS['__wp_test_dbdelta'], $GLOBALS['wpdb'], $GLOBALS['__wp_test_recurring_events'], $GLOBALS['__wp_test_cleared_hooks'], $GLOBALS['__wp_test_next_scheduled']);
    }

    #[Test]
    public function activationRunsTheProductHookWithoutBooting(): void
    {
        LifecycleKernel::$schemaVersion = 2;

        LifecycleKernel::activate();

        self::assertSame(['activate'], LifecycleKernel::$calls);
        // The schema reached the target first, with no container.
        self::assertSame(2, $GLOBALS['__wp_test_options']['lifecycle_schema_version'] ?? null);
        self::assertNotSame([], $GLOBALS['__wp_test_dbdelta']);
        // The next init flushes the product's rewrite rules.
        self::assertArrayNotHasKey('lifecycle_rewrite_fingerprint', $GLOBALS['__wp_test_options']);
        $this->assertNotBooted();
    }

    #[Test]
    public function uninstallRunsTheProductHook(): void
    {
        LifecycleKernel::uninstall();

        self::assertSame(['uninstall'], LifecycleKernel::$calls);
        self::assertArrayNotHasKey('lifecycle_rewrite_fingerprint', $GLOBALS['__wp_test_options']);
        $this->assertNotBooted();
    }

    #[Test]
    public function deactivationDeletesTheRewriteStateWithoutBooting(): void
    {
        LifecycleKernel::deactivate();

        self::assertSame([], LifecycleKernel::$calls);
        self::assertArrayNotHasKey('lifecycle_rewrite_fingerprint', $GLOBALS['__wp_test_options']);
        self::assertArrayNotHasKey('rewrite_rules', $GLOBALS['__wp_test_options']);
        $this->assertNotBooted();
    }

    #[Test]
    public function activationSchedulesTheSessionSweepOnce(): void
    {
        $hook = WpSessionGarbageCollector::hookFor('lifecycle');

        LifecycleKernel::activate();

        self::assertSame([['recurrence' => 'daily', 'hook' => $hook, 'args' => []]], array_map(
            static fn (array $event): array => ['recurrence' => $event['recurrence'], 'hook' => $event['hook'], 'args' => $event['args']],
            $GLOBALS['__wp_test_recurring_events'] ?? [],
        ));

        // Already scheduled: a second activation adds no second event.
        $GLOBALS['__wp_test_next_scheduled'][$hook] = time() + 60;
        LifecycleKernel::activate();
        self::assertCount(1, $GLOBALS['__wp_test_recurring_events']);
        $this->assertNotBooted();
    }

    #[Test]
    public function deactivationClearsTheSessionSweep(): void
    {
        LifecycleKernel::deactivate();

        self::assertSame([WpSessionGarbageCollector::hookFor('lifecycle')], $GLOBALS['__wp_test_cleared_hooks'] ?? []);
        $this->assertNotBooted();
    }

    #[Test]
    public function activationUpgradesAndSchedulesWithoutBooting(): void
    {
        LifecycleKernel::$schemaVersion = 1;

        LifecycleKernel::activate();

        self::assertSame(1, $GLOBALS['__wp_test_options']['lifecycle_schema_version'] ?? null);
        self::assertSame([WpSessionGarbageCollector::hookFor('lifecycle')], array_column($GLOBALS['__wp_test_recurring_events'], 'hook'));
        $this->assertNotBooted();
    }

    #[Test]
    public function activationResetsRecurringStateAndRewriteFingerprint(): void
    {
        $GLOBALS['__wp_test_options']['lifecycle_recurring_state'] = ['fingerprint' => 'old', 'hooks' => ['lifecycle_recurring_0a1b2c3d']];
        $GLOBALS['__wp_test_options']['lifecycle_messenger_parked'] = [['timestamp' => 1_700_000_000, 'args' => [['id' => 'p1', 'origin' => 'wp-cron']]]];
        $GLOBALS['__wp_test_cron'] = [];

        LifecycleKernel::activate();

        self::assertArrayNotHasKey('lifecycle_recurring_state', $GLOBALS['__wp_test_options'], 'the next reconcile writes the plan again');
        self::assertArrayNotHasKey('lifecycle_rewrite_fingerprint', $GLOBALS['__wp_test_options']);
        self::assertArrayNotHasKey('lifecycle_messenger_parked', $GLOBALS['__wp_test_options'], 'the parked messages are scheduled again');
        self::assertSame([['id' => 'p1', 'origin' => 'wp-cron']], array_values($GLOBALS['__wp_test_cron'][1_700_000_000]['lifecycle_messenger_envelope'])[0]['args']);
        $this->assertNotBooted();
    }

    #[Test]
    public function deactivationClearsScheduleDumpAndRewriteRules(): void
    {
        $message = [['id' => 'm1', 'origin' => 'wp-cron', 'redelivery' => 0]];
        $other = [['id' => 'o1', 'origin' => 'wp-cron', 'redelivery' => 0]];
        $GLOBALS['__wp_test_cron'] = [
            1_700_000_000 => [
                'lifecycle_messenger_envelope' => [md5(serialize($message)) => ['schedule' => false, 'args' => $message]],
                'globex_messenger_envelope' => [md5(serialize($other)) => ['schedule' => false, 'args' => $other]],
            ],
        ];
        $GLOBALS['__wp_test_options']['lifecycle_recurring_state'] = ['fingerprint' => 'f', 'hooks' => ['lifecycle_recurring_0a1b2c3d', 'globex_recurring_0a1b2c3d']];

        LifecycleKernel::deactivate();

        // The WP-Cron messages are parked: WP-Cron never consumes them without a callback.
        self::assertSame([['timestamp' => 1_700_000_000, 'args' => $message]], $GLOBALS['__wp_test_options']['lifecycle_messenger_parked']);
        self::assertSame([], $GLOBALS['__wp_test_cron'][1_700_000_000]['lifecycle_messenger_envelope']);
        self::assertNotSame([], $GLOBALS['__wp_test_cron'][1_700_000_000]['globex_messenger_envelope'], 'another product keeps its messages');

        // The recurring schedule is cleared, only the product's own hooks.
        self::assertArrayNotHasKey('lifecycle_recurring_state', $GLOBALS['__wp_test_options']);
        self::assertContains('lifecycle_recurring_0a1b2c3d', $GLOBALS['__wp_test_unscheduled_hooks']);
        self::assertContains('lifecycle_recurring_reconcile', $GLOBALS['__wp_test_unscheduled_hooks']);
        self::assertNotContains('globex_recurring_0a1b2c3d', $GLOBALS['__wp_test_unscheduled_hooks']);

        // The session sweep and the rewrite rules, as before.
        self::assertSame([WpSessionGarbageCollector::hookFor('lifecycle')], $GLOBALS['__wp_test_cleared_hooks']);
        self::assertArrayNotHasKey('rewrite_rules', $GLOBALS['__wp_test_options']);
        $this->assertNotBooted();

        unset($GLOBALS['__wp_test_cron'], $GLOBALS['__wp_test_unscheduled_hooks'], $GLOBALS['__wp_test_unscheduled_events']);
    }

    private function assertNotBooted(): void
    {
        try {
            LifecycleKernel::container();
            self::fail('A lifecycle entry must not boot the kernel.');
        } catch (KernelBootException $kernelBootException) {
            self::assertNull($kernelBootException->getPrevious());
        }
    }
}
