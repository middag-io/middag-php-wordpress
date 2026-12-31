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

use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Bus\WpRecurringScheduler;
use Middag\WordPress\Bus\WpRedelivery;
use Middag\WordPress\Database\Schema\WpDbDeltaSchemaBuilderAdapter;
use Middag\WordPress\Database\Schema\WpSchemaUpgradeRunningException;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Exception\WpTransactionOpenException;
use Middag\WordPress\Http\Session\WpSessionGarbageCollector;
use Middag\WordPress\Runtime\Contract\PluginUninstallInterface;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Database\Schema\FakeSchemaWpdb;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\FaultyKernel;
use Middag\WordPress\Tests\Runtime\Fixture\LifecycleKernel;
use Middag\WordPress\Tests\Runtime\Fixture\RecordingUninstall;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Container\ContainerInterface;
use RuntimeException;
use WpDieSignal;

/**
 * WP-011, lifecycle: `activate()` builds plain objects and never boots: it
 * upgrades the schema, schedules the session sweep once (WP-013), deletes the
 * recurring state and the rewrite fingerprint, schedules the parked WP-Cron
 * messages again and runs the plugin's `onActivate()`. `deactivate()` reads
 * no container: it parks the plugin's WP-Cron messages, clears the sweep, the
 * plugin's recurring hooks, the dump and the rewrite rules, and leaves another
 * plugin's. `uninstall()` runs the container-free cleanup and the
 * plugin's `onUninstall()`, then boots and runs the plugin's
 * `PluginUninstallInterface` entry when it registered one. A failed boot or a
 * throwing entry is logged and the uninstall returns, so WordPress still
 * deletes the plugin's files.
 *
 * @internal
 */
final class FixturePluginLifecycleTest extends DumpTestCase
{
    protected function setUp(): void
    {
        // The scheduling stubs are process-wide: start from none, whatever an
        // earlier test of the process left.
        foreach (['__wp_test_cron', '__wp_test_scheduled_events', '__wp_test_recurring_events', '__wp_test_next_scheduled', '__wp_test_cleared_hooks'] as $stub) {
            $GLOBALS[$stub] = [];
        }

        parent::setUp();
        RecordingUninstall::$runs = 0;
        RecordingUninstall::$fail = false;
        LifecycleKernel::$calls = [];
        LifecycleKernel::$schemaVersion = 0;
        $GLOBALS['__wp_test_options'] = ['dumped_rewrite_fingerprint' => 'abc'];

        require_once __DIR__ . '/../stubs/wp-schema-stubs.php';
    }

    protected function tearDown(): void
    {
        DumpKernel::$change = null;
        FaultyKernel::$failAt = FaultyKernel::WIRE;
        LifecycleKernel::reset();
        RecordingUninstall::$runs = 0;
        RecordingUninstall::$fail = false;
        LifecycleKernel::$calls = [];
        LifecycleKernel::$schemaVersion = 0;
        unset(
            $GLOBALS['__wp_test_transients'],
            $GLOBALS['__wp_test_transient_expiry'],
            $GLOBALS['__wp_test_transient_deadline'],
            $GLOBALS['__wp_test_options'],
            $GLOBALS['__wp_test_option_autoload'],
            $GLOBALS['__wp_test_dbdelta'],
            $GLOBALS['__wp_test_did_action'],
            $GLOBALS['wpdb'],
            $GLOBALS['__wp_test_cron'],
            $GLOBALS['__wp_test_next_scheduled'],
            $GLOBALS['__wp_test_recurring_events'],
            $GLOBALS['__wp_test_scheduled_events'],
            $GLOBALS['__wp_test_unscheduled_events'],
            $GLOBALS['__wp_test_unscheduled_hooks'],
            $GLOBALS['__wp_test_cleared_hooks'],
        );
        parent::tearDown();
    }

    /**
     * A page does not wait for the upgrade of another request, and does not stop
     * for it; whoever activates the plugin is told.
     */
    #[Test]
    public function aPageStartsWhileAnotherRequestUpgradesTheTablesAndAnActivationIsTold(): void
    {
        $this->schemaHost();
        LifecycleKernel::$schemaVersion = 1;
        $GLOBALS['__wp_test_options']['lifecycle_schema_version_lock'] = time() . '|other';

        try {
            LifecycleKernel::activate();
            self::fail('The activation said nothing.');
        } catch (WpSchemaUpgradeRunningException) {
            self::assertSame([], $GLOBALS['__wp_test_dbdelta']);
        }

        LifecycleKernel::init();

        self::assertInstanceOf(ContainerInterface::class, LifecycleKernel::container());
        self::assertSame([], $GLOBALS['__wp_test_dbdelta']);
        self::assertStringContainsString('started with its tables of before', $this->log());
        self::assertSame(60, $GLOBALS['__wp_test_transient_expiry']['lifecycle_upgrade_told'] ?? null);

        WpKernel::resetAll();
        LifecycleKernel::init();

        self::assertSame(1, substr_count($this->log(), 'started with its tables of before'), 'once a minute, and not in each page');
    }

    #[Test]
    public function aPageStartsWithItsTablesOfBeforeWhileATransactionIsOpen(): void
    {
        $this->schemaHost();
        LifecycleKernel::$schemaVersion = 1;
        $GLOBALS['wpdb']->middaglib_transaction_state = (object) ['version' => 1, 'depth' => 1, 'ended' => false];

        try {
            LifecycleKernel::activate();
            self::fail('The activation said nothing.');
        } catch (WpTransactionOpenException) {
            self::assertSame([], $GLOBALS['__wp_test_dbdelta']);
        }

        LifecycleKernel::init();

        self::assertInstanceOf(ContainerInterface::class, LifecycleKernel::container());
        self::assertSame([], $GLOBALS['__wp_test_dbdelta']);
        self::assertStringContainsString('started with its tables of before: a transaction is open', $this->log());
    }

    /**
     * Nothing is removed, who asked reads why, and the next one removes all.
     */
    #[Test]
    #[DataProvider('statesWithATransaction')]
    public function anUninstallWithATransactionOpenIsRefusedBeforeItsFirstStep(mixed $state): void
    {
        $this->schemaHost();
        LifecycleKernel::$withEntry = true;
        $GLOBALS['__wp_test_options']['lifecycle_rewrite_fingerprint'] = 'abc';
        $options = $GLOBALS['__wp_test_options'];
        $GLOBALS['wpdb']->middaglib_transaction_state = $state;

        try {
            LifecycleKernel::uninstall();
            self::fail('The uninstall ran.');
        } catch (WpDieSignal $answer) {
            self::assertSame('The plugin &quot;lifecycle&quot; was not deleted: another plugin was saving at that moment. Nothing was removed. Try again.', $answer->getMessage());
            self::assertSame(['response' => 409, 'back_link' => true], $answer->wpArgs);
        }

        self::assertSame([], LifecycleKernel::$calls);
        self::assertSame(0, RecordingUninstall::$runs);
        self::assertSame($options, $GLOBALS['__wp_test_options']);
        self::assertSame([], $GLOBALS['wpdb']->sent);
        $this->assertNotBooted(LifecycleKernel::class);

        WpKernel::resetAll();
        $GLOBALS['wpdb']->middaglib_transaction_state = null;
        LifecycleKernel::uninstall();

        self::assertSame(1, RecordingUninstall::$runs);
        self::assertSame(['uninstall'], LifecycleKernel::$calls);
        self::assertArrayNotHasKey('lifecycle_rewrite_fingerprint', $GLOBALS['__wp_test_options']);
    }

    /** @return iterable<string, array{mixed}> */
    public static function statesWithATransaction(): iterable
    {
        yield 'of this format' => [(object) ['version' => 2, 'depth' => 1, 'ended' => false]];

        yield 'of another format' => [(object) ['version' => 1, 'depth' => 2, 'ended' => false]];

        yield 'one that cannot be read' => ['x'];
    }

    /**
     * The step of the plugin left a transaction open. Its tables go all the same,
     * the ones of another plugin do not, and after the end all is refused again.
     */
    #[Test]
    #[DataProvider('endsOfAnUninstall')]
    public function fromItsStartOnAnUninstallChangesTheTablesOfItsPluginOnly(bool $throws): void
    {
        $this->schemaHost();
        LifecycleKernel::$schemaVersion = 1;
        LifecycleKernel::$withFailureTable = true;
        $drop = static fn (string $prefix): mixed => (new WpDbDeltaSchemaBuilderAdapter($GLOBALS['wpdb'], new WpTableNames($GLOBALS['wpdb'], $prefix), new SchemaBuilder()))->dropTable('notes');
        $other = null;
        LifecycleKernel::$onUninstall = static function () use ($drop, $throws, &$other): void {
            $GLOBALS['wpdb']->middaglib_transaction_state = (object) ['version' => 2, 'depth' => 1, 'ended' => false];
            $drop('lifecycle_');

            try {
                $drop('orders_');
            } catch (WpTransactionOpenException $wpTransactionOpenException) {
                $other = $wpTransactionOpenException;
            }

            if ($throws) {
                throw new RuntimeException('the step');
            }
        };

        try {
            LifecycleKernel::uninstall();
            self::assertFalse($throws);
        } catch (RuntimeException $runtimeException) {
            self::assertSame('the step', $runtimeException->getMessage());
        }

        self::assertSame(['DROP TABLE IF EXISTS wp_lifecycle_messenger_failures', 'DROP TABLE IF EXISTS `wp_lifecycle_notes`'], array_values(preg_grep('/^DROP/', $GLOBALS['wpdb']->sent)));
        self::assertInstanceOf(WpTransactionOpenException::class, $other);
        self::assertStringContainsString('goes on in the uninstall with a transaction open', $this->log());

        $this->expectException(WpTransactionOpenException::class);
        $drop('lifecycle_');
    }

    /** @return iterable<string, array{bool}> */
    public static function endsOfAnUninstall(): iterable
    {
        yield 'it ends well' => [false];

        yield 'it throws' => [true];
    }

    #[Test]
    public function uninstallBootsAndRemovesEverything(): void
    {
        // A plugin with a schema, a purge in onUninstall() and an entry.
        $this->schemaHost();
        LifecycleKernel::$schemaVersion = 1;
        LifecycleKernel::$purge = true;
        LifecycleKernel::$withEntry = true;
        $GLOBALS['__wp_test_options']['lifecycle_rewrite_fingerprint'] = 'abc';

        LifecycleKernel::uninstall();

        self::assertSame(1, RecordingUninstall::$runs, "the plugin's entry ran after the boot");
        $this->assertNothingLeft();
    }

    #[Test]
    public function aPluginWithoutAnEntryNeverBootsOnUninstall(): void
    {
        // The same plugin with no entry: nothing boots, so nothing is written again.
        $this->schemaHost();
        LifecycleKernel::$schemaVersion = 1;
        LifecycleKernel::$purge = true;
        $GLOBALS['__wp_test_options']['lifecycle_rewrite_fingerprint'] = 'abc';

        LifecycleKernel::uninstall();

        self::assertSame([], $GLOBALS['__wp_test_dbdelta'], 'no schema step ran');
        self::assertSame([], $GLOBALS['__wp_test_recurring_events'], 'no sweep was scheduled');
        $this->assertNotBooted(LifecycleKernel::class);
        $this->assertNothingLeft();
        self::assertStringNotContainsString('uninstall', $this->log());
    }

    #[Test]
    public function aThrowingEntryIsLoggedAndTheCleanupStillRuns(): void
    {
        $this->schemaHost();
        LifecycleKernel::$schemaVersion = 1;
        LifecycleKernel::$purge = true;
        LifecycleKernel::$withEntry = true;
        RecordingUninstall::$fail = true;

        LifecycleKernel::uninstall();

        self::assertSame(1, RecordingUninstall::$runs);
        self::assertStringContainsString('The uninstall entry of the plugin lifecycle failed', $this->log());
        $this->assertNothingLeft();
    }

    #[Test]
    public function aFailedBootIsLoggedAndTheCleanupStillRuns(): void
    {
        $this->schemaHost();
        LifecycleKernel::$schemaVersion = 1;
        LifecycleKernel::$purge = true;
        LifecycleKernel::$withEntry = true;
        LifecycleKernel::$failBuild = true;
        $GLOBALS['__wp_test_options']['lifecycle_rewrite_fingerprint'] = 'abc';

        LifecycleKernel::uninstall();

        self::assertSame(0, RecordingUninstall::$runs);
        self::assertStringContainsString('The plugin lifecycle did not boot on uninstall; its uninstall entry did not run', $this->log());
        $this->assertNothingLeft();
    }

    #[Test]
    public function theVersionOfTheTablesGoesOnlyWhenNoTableIsLeft(): void
    {
        $this->schemaHost();
        LifecycleKernel::$schemaVersion = 3;
        $GLOBALS['__wp_test_options']['lifecycle_schema_version'] = 3;
        $wpdb = $GLOBALS['wpdb'];
        self::assertInstanceOf(FakeSchemaWpdb::class, $wpdb);
        $wpdb->tables = ['wp_lifecycle_widgets' => ['columns' => ['id'], 'indexes' => []]];

        LifecycleKernel::uninstall();
        self::assertSame(3, $GLOBALS['__wp_test_options']['lifecycle_schema_version'] ?? null, 'the data is there, and so is its version');

        $wpdb->tables = [];
        LifecycleKernel::uninstall();
        self::assertArrayNotHasKey('lifecycle_schema_version', $GLOBALS['__wp_test_options']);
    }

    #[Test]
    public function theVersionOfTheTablesStaysWhenTheDatabaseDoesNotAnswer(): void
    {
        $this->schemaHost();
        LifecycleKernel::$schemaVersion = 3;
        $GLOBALS['__wp_test_options']['lifecycle_schema_version'] = 3;
        $GLOBALS['wpdb'] = new class extends FakeSchemaWpdb {
            public function get_var(?string $query = null, int $x = 0, int $y = 0): ?string
            {
                if (!str_starts_with((string) $query, 'SHOW TABLES')) {
                    return parent::get_var($query, $x, $y);
                }

                $this->last_error = 'MySQL server has gone away';

                return null;
            }
        };

        LifecycleKernel::uninstall();

        self::assertSame(3, $GLOBALS['__wp_test_options']['lifecycle_schema_version'] ?? null, 'no answer does not say that the tables are gone');
    }

    #[Test]
    public function aPluginWithADumpAddsItsTestToSiteHealth(): void
    {
        $GLOBALS['__wp_test_filters'] = [];
        DumpKernel::init();

        self::assertCount(1, $GLOBALS['__wp_test_filters']['site_status_tests'] ?? []);
    }

    #[Test]
    public function activationUpgradesAndSchedulesWithoutBooting(): void
    {
        $this->schemaHost();
        LifecycleKernel::$schemaVersion = 1;
        $messenger = WpMessengerHooks::hookFor('lifecycle');
        $GLOBALS['__wp_test_options']['lifecycle' . WpRedelivery::PARKED_OPTION_SUFFIX] = [['timestamp' => 1_700_000_000, 'args' => [['id' => 'm1']]]];

        LifecycleKernel::activate();

        self::assertSame(1, $GLOBALS['__wp_test_options']['lifecycle_schema_version'] ?? null, 'the schema reached the target');
        self::assertNotSame([], $GLOBALS['__wp_test_dbdelta'], 'the schema upgrade ran');
        self::assertSame([WpSessionGarbageCollector::hookFor('lifecycle')], array_column($GLOBALS['__wp_test_recurring_events'] ?? [], 'hook'), 'the sweep is scheduled');
        self::assertSame('daily', $GLOBALS['__wp_test_recurring_events'][0]['recurrence']);
        self::assertSame([['timestamp' => 1_700_000_000, 'hook' => $messenger, 'args' => [['id' => 'm1']]]], $GLOBALS['__wp_test_scheduled_events'] ?? [], 'the parked message is scheduled again');
        self::assertArrayNotHasKey('lifecycle' . WpRedelivery::PARKED_OPTION_SUFFIX, $GLOBALS['__wp_test_options']);
        $this->assertNotBooted(LifecycleKernel::class);
    }

    #[Test]
    public function activationResetsRecurringStateAndRewriteFingerprint(): void
    {
        $GLOBALS['__wp_test_options'] = [
            'lifecycle' . WpRecurringScheduler::STATE_SUFFIX => ['fingerprint' => 'f', 'hooks' => []],
            'lifecycle_rewrite_fingerprint' => 'abc',
            'other' . WpRecurringScheduler::STATE_SUFFIX => ['fingerprint' => 'g', 'hooks' => []],
            'other_rewrite_fingerprint' => 'def',
        ];

        LifecycleKernel::activate();

        self::assertArrayNotHasKey('lifecycle' . WpRecurringScheduler::STATE_SUFFIX, $GLOBALS['__wp_test_options'], 'the next reconcile writes the plan');
        self::assertArrayNotHasKey('lifecycle_rewrite_fingerprint', $GLOBALS['__wp_test_options'], 'the next init flushes the rules');
        self::assertArrayHasKey('other' . WpRecurringScheduler::STATE_SUFFIX, $GLOBALS['__wp_test_options'], "another plugin's state stays");
        self::assertArrayHasKey('other_rewrite_fingerprint', $GLOBALS['__wp_test_options'], "another plugin's fingerprint stays");
        $this->assertNotBooted(LifecycleKernel::class);
    }

    #[Test]
    public function deactivationClearsScheduleDumpAndRewriteRules(): void
    {
        DumpKernel::init();
        self::assertNotSame([], $this->dumpFiles(), 'a boot wrote the dump');
        WpKernel::resetAll();

        $own = WpMessengerHooks::hookFor('dumped');
        $other = WpMessengerHooks::hookFor('other');
        $GLOBALS['__wp_test_cron'] = [
            1_700_000_000 => [
                $own => [md5(serialize([['id' => 'm1']])) => ['schedule' => false, 'args' => [['id' => 'm1']]]],
                $other => [md5(serialize([['id' => 'o1']])) => ['schedule' => false, 'args' => [['id' => 'o1']]]],
            ],
        ];
        $GLOBALS['__wp_test_options'] = [
            'dumped' . WpRecurringScheduler::STATE_SUFFIX => ['fingerprint' => 'f', 'hooks' => ['dumped_recurring_0123abcd', 'other_recurring_0123abcd']],
            'other' . WpRecurringScheduler::STATE_SUFFIX => ['fingerprint' => 'g', 'hooks' => ['other_recurring_0123abcd']],
            'dumped_rewrite_fingerprint' => 'abc',
            'other_rewrite_fingerprint' => 'def',
            'rewrite_rules' => ['^dumped/?$' => 'index.php'],
        ];

        DumpKernel::deactivate();

        // The plugin's WP-Cron messages are parked, another plugin's stay scheduled.
        self::assertSame([['timestamp' => 1_700_000_000, 'args' => [['id' => 'm1']]]], $GLOBALS['__wp_test_options']['dumped' . WpRedelivery::PARKED_OPTION_SUFFIX] ?? null);
        self::assertSame([], $GLOBALS['__wp_test_cron'][1_700_000_000][$own] ?? []);
        self::assertNotSame([], $GLOBALS['__wp_test_cron'][1_700_000_000][$other] ?? []);
        self::assertArrayNotHasKey('other' . WpRedelivery::PARKED_OPTION_SUFFIX, $GLOBALS['__wp_test_options']);

        // The sweep and the plugin's recurring hooks are cleared, never another plugin's.
        self::assertContains(WpSessionGarbageCollector::hookFor('dumped'), $GLOBALS['__wp_test_cleared_hooks'] ?? []);
        self::assertNotContains(WpSessionGarbageCollector::hookFor('other'), $GLOBALS['__wp_test_cleared_hooks'] ?? []);
        $unscheduled = $GLOBALS['__wp_test_unscheduled_hooks'] ?? [];
        self::assertContains('dumped_recurring_0123abcd', $unscheduled);
        self::assertContains('dumped_recurring_reconcile', $unscheduled);
        self::assertNotContains('other_recurring_0123abcd', $unscheduled, "another plugin's recurring hook stays");
        self::assertArrayNotHasKey('dumped' . WpRecurringScheduler::STATE_SUFFIX, $GLOBALS['__wp_test_options']);
        self::assertArrayHasKey('other' . WpRecurringScheduler::STATE_SUFFIX, $GLOBALS['__wp_test_options']);

        // The dump, the rewrite fingerprint and the rewrite rules are gone.
        self::assertSame([], $this->dumpFiles(), 'the dump is cleared');
        self::assertArrayNotHasKey('dumped_rewrite_fingerprint', $GLOBALS['__wp_test_options']);
        self::assertArrayNotHasKey('rewrite_rules', $GLOBALS['__wp_test_options'], 'WordPress rebuilds its rules on the next request');
        self::assertArrayHasKey('other_rewrite_fingerprint', $GLOBALS['__wp_test_options']);
        $this->assertNotBooted(DumpKernel::class);
    }

    #[Test]
    public function activationRunsThePluginHookWithoutBooting(): void
    {
        LifecycleKernel::activate();

        self::assertSame(['activate'], LifecycleKernel::$calls);
        $this->assertNotBooted(LifecycleKernel::class);
    }

    #[Test]
    public function uninstallRunsThePluginHook(): void
    {
        LifecycleKernel::uninstall();

        self::assertSame(['uninstall'], LifecycleKernel::$calls);
    }

    #[Test]
    public function activationSchedulesTheSessionSweepOnce(): void
    {
        $sweep = WpSessionGarbageCollector::hookFor('lifecycle');

        LifecycleKernel::activate();
        self::assertSame([$sweep], array_column($GLOBALS['__wp_test_recurring_events'] ?? [], 'hook'));

        // A second activation finds it scheduled and schedules no second one.
        $GLOBALS['__wp_test_next_scheduled'] = [$sweep => time() + 3600];
        LifecycleKernel::activate();
        self::assertSame([$sweep], array_column($GLOBALS['__wp_test_recurring_events'] ?? [], 'hook'));
    }

    #[Test]
    public function deactivationClearsTheSessionSweep(): void
    {
        DumpKernel::deactivate();

        self::assertSame([WpSessionGarbageCollector::hookFor('dumped')], $GLOBALS['__wp_test_cleared_hooks'] ?? []);
        $this->assertNotBooted(DumpKernel::class);
    }

    /**
     * A host where the schema upgrade can run: `plugins_loaded` has fired
     * (the activation request) and `$wpdb` records `dbDelta()`.
     */
    /**
     * The state every uninstall leaves: the purge, the container-free
     * cleanup and the session sweep ran last, whatever the boot wrote before.
     */
    private function assertNothingLeft(): void
    {
        self::assertSame('uninstall', LifecycleKernel::$calls[array_key_last(LifecycleKernel::$calls) ?? 0] ?? null, 'onUninstall() ran');
        self::assertArrayNotHasKey('lifecycle_schema_version', $GLOBALS['__wp_test_options'], 'the purge is not undone');
        self::assertArrayNotHasKey('lifecycle_rewrite_fingerprint', $GLOBALS['__wp_test_options']);
        self::assertArrayNotHasKey('lifecycle_version_started', $GLOBALS['__wp_test_options']);
        self::assertContains(WpSessionGarbageCollector::hookFor('lifecycle'), $GLOBALS['__wp_test_cleared_hooks'], 'the session sweep is cleared last');
        self::assertSame([], $this->dumpFiles(), 'no container dump is left');
    }

    private function schemaHost(): void
    {
        $GLOBALS['__wp_test_dbdelta'] = [];
        $GLOBALS['__wp_test_did_action'] = ['plugins_loaded' => 1];
        $GLOBALS['wpdb'] = new FakeSchemaWpdb();
    }

    /**
     * @param class-string<WpKernel> $kernel
     */
    private function assertNotBooted(string $kernel): void
    {
        try {
            $kernel::container();
            self::fail($kernel . ' booted.');
        } catch (KernelBootException) {
            $this->addToAssertionCount(1);
        }
    }
}
