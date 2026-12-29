<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Database\Schema;

use Closure;
use InvalidArgumentException;
use LogicException;
use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\WordPress\Database\Schema\WpDbDeltaSchemaBuilderAdapter;
use Middag\WordPress\Database\Schema\WpMigrationRunner;
use Middag\WordPress\Database\Schema\WpSchemaUpgrader;
use Middag\WordPress\Database\Schema\WpSchemaUpgradeRunningException;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Persistence\VersionTracker;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Tests\Database\Schema\Fixtures\OwnersSchema;
use Middag\WordPress\Tests\Database\Schema\Fixtures\WidgetsSchema;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 */
final class WpSchemaUpgraderTest extends TestCase
{
    private const string VERSION = 'acme_schema_version';

    private const string LOCK = 'acme_schema_version_lock';

    private FakeSchemaWpdb $wpdb;

    private WpSchemaUpgrader $upgrader;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 2) . '/stubs/wp-schema-stubs.php';

        $GLOBALS['__wp_test_options'] = [];
        $GLOBALS['__wp_test_dbdelta'] = [];
        $GLOBALS['__wp_test_dbdelta_messages'] = [];
        unset($GLOBALS['__wp_test_dbdelta_throw']);

        $this->wpdb = new FakeSchemaWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;
        $builder = (new SchemaBuilder())->loadFromClasses([WidgetsSchema::class, OwnersSchema::class]);
        $adapter = new WpDbDeltaSchemaBuilderAdapter($this->wpdb, new WpTableNames($this->wpdb, 'acme_'), $builder);
        $this->upgrader = new WpSchemaUpgrader(
            WpMigrationRunner::make($builder, $adapter, new VersionTracker(self::VERSION)),
            3,
        );
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb'], $GLOBALS['__wp_test_named_lock'], $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_option_autoload'], $GLOBALS['__wp_test_dbdelta'], $GLOBALS['__wp_test_dbdelta_messages'], $GLOBALS['__wp_test_dbdelta_throw']);
    }

    #[Test]
    public function runsOnceUnderALockAndKeepsVersionOnFailure(): void
    {
        self::assertTrue($this->upgrader->isBehind());

        // A version of 0 installs, sets the version last and releases the lock.
        $this->upgrader->run();

        self::assertSame(3, $GLOBALS['__wp_test_options'][self::VERSION]);
        self::assertArrayNotHasKey(self::LOCK, $GLOBALS['__wp_test_options']);
        self::assertNotEmpty($GLOBALS['__wp_test_dbdelta']);
        self::assertFalse($this->upgrader->isBehind());

        // Once up to date, run() changes nothing.
        $GLOBALS['__wp_test_dbdelta'] = [];
        $this->upgrader->run();
        self::assertSame([], $GLOBALS['__wp_test_dbdelta']);

        // A lower version upgrades (never installs) and ends at the target.
        $GLOBALS['__wp_test_options'][self::VERSION] = 1;
        $this->wpdb->tables = ['wp_acme_widgets' => ['columns' => ['id'], 'indexes' => []], 'wp_acme_owners' => ['columns' => ['id', 'name'], 'indexes' => ['PRIMARY' => ['id']]]];
        $this->upgrader->run();
        self::assertSame(3, $GLOBALS['__wp_test_options'][self::VERSION]);
        self::assertArrayNotHasKey(self::LOCK, $GLOBALS['__wp_test_options']);

        $this->wpdb->tables = [];

        // A fresh lock held by another request: this run says so, does nothing and leaves the lock alone.
        $GLOBALS['__wp_test_options'][self::VERSION] = 0;
        $GLOBALS['__wp_test_options'][self::LOCK] = time();
        $GLOBALS['__wp_test_dbdelta'] = [];
        $this->assertAnotherRuns($this->upgrader);
        self::assertSame([], $GLOBALS['__wp_test_dbdelta']);
        self::assertSame(0, $GLOBALS['__wp_test_options'][self::VERSION]);
        self::assertArrayHasKey(self::LOCK, $GLOBALS['__wp_test_options']);

        // A lock older than 120 seconds is replaced.
        $GLOBALS['__wp_test_options'][self::LOCK] = time() - 121;
        $this->upgrader->run();
        self::assertSame(3, $GLOBALS['__wp_test_options'][self::VERSION]);
        self::assertArrayNotHasKey(self::LOCK, $GLOBALS['__wp_test_options']);

        // A failure leaves the version unchanged, releases the lock and propagates.
        $this->wpdb->tables = [];
        $GLOBALS['__wp_test_options'][self::VERSION] = 0;
        $GLOBALS['__wp_test_dbdelta_throw'] = 'disk full';

        try {
            $this->upgrader->run();
            self::fail('The failure must propagate.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('disk full', $runtimeException->getMessage());
        }

        self::assertSame(0, $GLOBALS['__wp_test_options'][self::VERSION]);
        self::assertArrayNotHasKey(self::LOCK, $GLOBALS['__wp_test_options']);

        // The next request retries the step.
        unset($GLOBALS['__wp_test_dbdelta_throw']);
        $this->upgrader->run();
        self::assertSame(3, $GLOBALS['__wp_test_options'][self::VERSION]);
    }

    #[Test]
    public function aChangedColumnAloneKeepsTheVersionAndTheNextRunFailsAgain(): void
    {
        $GLOBALS['__wp_test_options'][self::VERSION] = 1;
        $this->wpdb->tables = [
            'wp_acme_widgets' => ['columns' => ['id', 'title', 'quantity', 'notes'], 'indexes' => ['PRIMARY' => ['id'], 'owner' => ['owner_id'], 'title_idx' => ['title'], 'quantity_uniq' => ['quantity', 'title']]],
            'wp_acme_owners' => ['columns' => ['id', 'name'], 'indexes' => ['PRIMARY' => ['id']]],
        ];
        $GLOBALS['__wp_test_dbdelta_messages'] = ['Changed type of wp_acme_widgets.quantity from int to bigint'];

        for ($run = 1; $run <= 2; ++$run) {
            try {
                $this->upgrader->run();
                self::fail('A changed column type was skipped and the version advanced.');
            } catch (MiddagPersistenceException $exception) {
                self::assertStringContainsString('quantity', $exception->getMessage());
            }

            self::assertSame(1, $GLOBALS['__wp_test_options'][self::VERSION]);
            self::assertArrayNotHasKey(self::LOCK, $GLOBALS['__wp_test_options']);
            self::assertTrue($this->upgrader->isBehind());
        }
    }

    #[Test]
    public function thePluginsStepRunsInsideTheLockBeforeAnUpgradeAndNeverOnAnInstall(): void
    {
        $calls = [];
        $upgrader = $this->upgraderWith(function (int $from, int $to) use (&$calls): void {
            $calls[] = [$from, $to, \array_key_exists(self::LOCK, $GLOBALS['__wp_test_options']), $GLOBALS['__wp_test_dbdelta']];
        });

        $upgrader->run();
        self::assertSame([], $calls, 'an install has nothing to migrate');

        $GLOBALS['__wp_test_options'][self::VERSION] = 1;
        $GLOBALS['__wp_test_dbdelta'] = [];
        $upgrader->run();

        self::assertCount(1, $calls);
        self::assertSame([1, 3, true, []], $calls[0], 'from the stored version, inside the lock, before any dbDelta()');
        self::assertSame(3, $GLOBALS['__wp_test_options'][self::VERSION]);
    }

    #[Test]
    public function anInstallOverTablesThatExistRunsTheStepFromVersionZero(): void
    {
        $this->wpdb->tables = [
            'wp_acme_widgets' => ['columns' => ['id', 'title', 'quantity', 'notes'], 'indexes' => ['PRIMARY' => ['id'], 'owner' => ['owner_id'], 'title_idx' => ['title'], 'quantity_uniq' => ['quantity', 'title']]],
        ];
        $GLOBALS['__wp_test_dbdelta_messages'] = ['Changed type of wp_acme_widgets.quantity from int to bigint'];
        $calls = [];

        // The version option is gone, the tables of an earlier version are not:
        // the step brings them in line before the install compares them.
        $this->upgraderWith(static function (int $from, int $to) use (&$calls): void {
            $calls[] = [$from, $to];
            $GLOBALS['__wp_test_dbdelta_messages'] = [];
        })->run();

        self::assertSame([[0, 3]], $calls);
        self::assertSame(3, $GLOBALS['__wp_test_options'][self::VERSION]);
    }

    #[Test]
    public function aRunThatLostItsLockLeavesTheNewHoldersLock(): void
    {
        $GLOBALS['__wp_test_options'][self::VERSION] = 1;

        // The step outlives the timeout and another request takes the lock.
        $this->upgraderWith(static function (): void {
            $GLOBALS['__wp_test_options'][self::LOCK] = (time() + 1) . '|other';
        })->run();

        self::assertSame((time() + 1) . '|other', $GLOBALS['__wp_test_options'][self::LOCK] ?? null, "the other request's lock stays");
        self::assertSame(3, $GLOBALS['__wp_test_options'][self::VERSION]);
    }

    #[Test]
    public function anOldLockIsTakenOnlyWhenItsRequestIsGone(): void
    {
        $old = (time() - 121) . '|running';
        $GLOBALS['__wp_test_options'][self::VERSION] = 1;
        $GLOBALS['__wp_test_options'][self::LOCK] = $old;
        $GLOBALS['__wp_test_named_lock'] = '0';

        $this->assertAnotherRuns($this->upgraderWith(static fn (): never => self::fail('Its request still runs.')));

        self::assertSame($old, $GLOBALS['__wp_test_options'][self::LOCK]);
        self::assertSame(1, $GLOBALS['__wp_test_options'][self::VERSION]);
    }

    /**
     * SQLite, a cluster that refuses named locks: the 120 seconds decide
     * alone, a fresh lock is respected and an old one is taken.
     */
    #[Test]
    public function withoutNamedLocksTheAgeDecidesAlone(): void
    {
        $GLOBALS['__wp_test_named_lock'] = null;
        $GLOBALS['__wp_test_options'][self::VERSION] = 1;
        $GLOBALS['__wp_test_options'][self::LOCK] = (time() - 60) . '|other';
        $runs = 0;
        $upgrader = $this->upgraderWith(static function () use (&$runs): void {
            ++$runs;
        });

        $this->assertAnotherRuns($upgrader);
        self::assertSame(0, $runs);

        $GLOBALS['__wp_test_options'][self::LOCK] = (time() - 121) . '|dead';
        $upgrader->run();
        self::assertSame(1, $runs);
        self::assertSame(3, $GLOBALS['__wp_test_options'][self::VERSION]);
        self::assertArrayNotHasKey(self::LOCK, $GLOBALS['__wp_test_options']);
    }

    #[Test]
    public function twoSitesOfOneDatabaseServerNeverWaitForEachOther(): void
    {
        $statements = [];

        foreach (['wp_options', 'wp_2_options'] as $options) {
            $this->wpdb->calls = [];
            $this->wpdb->options = $options;
            $GLOBALS['__wp_test_options'] = [self::VERSION => 1];
            $this->upgraderWith(static fn (): null => null)->run();

            $taken = array_values(array_filter(array_map(static fn (array $call): string => $call['method'] === 'get_var' ? (string) $call['args'][0] : '', $this->wpdb->calls), static fn (string $sql): bool => str_contains($sql, 'GET_LOCK')));
            self::assertNotSame([], $taken);
            self::assertStringContainsString("DATABASE(), '.', '" . $options . '.' . self::LOCK . "'", $taken[0], 'the name carries the database and the table prefix');
            $statements[] = $taken[0];
        }

        self::assertCount(2, array_unique($statements));
    }

    #[Test]
    public function aStepThatAppliesTheColumnChangeLetsTheUpgradeFinish(): void
    {
        $GLOBALS['__wp_test_options'][self::VERSION] = 1;
        $this->wpdb->tables = [
            'wp_acme_widgets' => ['columns' => ['id', 'title', 'quantity', 'notes'], 'indexes' => ['PRIMARY' => ['id'], 'owner' => ['owner_id'], 'title_idx' => ['title'], 'quantity_uniq' => ['quantity', 'title']]],
            'wp_acme_owners' => ['columns' => ['id', 'name'], 'indexes' => ['PRIMARY' => ['id']]],
        ];
        $GLOBALS['__wp_test_dbdelta_messages'] = ['Changed type of wp_acme_widgets.quantity from int to bigint'];

        // The plugin's ALTER brings the column in line with its declaration.
        $this->upgraderWith(static function (): void {
            $GLOBALS['__wp_test_dbdelta_messages'] = [];
        })->run();

        self::assertSame(3, $GLOBALS['__wp_test_options'][self::VERSION]);
    }

    #[Test]
    public function aStepThatThrowsKeepsTheVersionAndReleasesTheLock(): void
    {
        $GLOBALS['__wp_test_options'][self::VERSION] = 1;

        try {
            $this->upgraderWith(static function (): never {
                throw new RuntimeException('alter failed');
            })->run();
            self::fail('The step must propagate.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('alter failed', $runtimeException->getMessage());
        }

        self::assertSame(1, $GLOBALS['__wp_test_options'][self::VERSION]);
        self::assertArrayNotHasKey(self::LOCK, $GLOBALS['__wp_test_options']);
    }

    #[Test]
    public function aLockIsNotTakenOverWhileItIsFresh(): void
    {
        $GLOBALS['__wp_test_options'][self::LOCK] = time() - 119;

        $this->assertAnotherRuns($this->upgrader);

        self::assertSame([], $GLOBALS['__wp_test_dbdelta']);
        self::assertTrue($this->upgrader->isBehind());
    }

    #[Test]
    public function aRunWithoutTheDatabaseIsRefused(): void
    {
        unset($GLOBALS['wpdb']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('$wpdb');

        $this->upgrader->run();
    }

    #[Test]
    public function aTargetBelowOneIsRefused(): void
    {
        $builder = new SchemaBuilder();
        $adapter = new WpDbDeltaSchemaBuilderAdapter($this->wpdb, new WpTableNames($this->wpdb, ''), $builder);
        $runner = WpMigrationRunner::make($builder, $adapter, new VersionTracker(self::VERSION));

        $this->expectException(InvalidArgumentException::class);

        new WpSchemaUpgrader($runner, 0);
    }

    #[Test]
    public function aFailureTableWithoutTheConnectionIsRefused(): void
    {
        $builder = new SchemaBuilder();
        $adapter = new WpDbDeltaSchemaBuilderAdapter($this->wpdb, new WpTableNames($this->wpdb, ''), $builder);
        $runner = WpMigrationRunner::make($builder, $adapter, new VersionTracker(self::VERSION));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('skipped silently');

        new WpSchemaUpgrader($runner, 1, 'acme_messenger_failures');
    }

    #[Test]
    public function forPluginNeedsNoContainer(): void
    {
        $GLOBALS['wpdb'] = $this->wpdb;

        try {
            $upgrader = WpSchemaUpgrader::forPlugin(
                new WpPluginOptions(pluginFile: '/var/www/wp-content/plugins/acme/acme.php', componentName: 'acme', tablePrefix: 'acme_', schemaVersion: 2),
                [WidgetsSchema::class, OwnersSchema::class],
            );

            self::assertTrue($upgrader->isBehind());

            $upgrader->run();

            self::assertSame(2, $GLOBALS['__wp_test_options']['acme_schema_version']);
            self::assertFalse($upgrader->isBehind());
            self::assertStringContainsString('wp_acme_widgets', (string) json_encode($GLOBALS['__wp_test_dbdelta']));
        } finally {
            unset($GLOBALS['wpdb']);
        }
    }

    /**
     * @param Closure(int, int): void $step
     */
    private function upgraderWith(Closure $step): WpSchemaUpgrader
    {
        $builder = (new SchemaBuilder())->loadFromClasses([WidgetsSchema::class, OwnersSchema::class]);
        $adapter = new WpDbDeltaSchemaBuilderAdapter($this->wpdb, new WpTableNames($this->wpdb, 'acme_'), $builder);

        return new WpSchemaUpgrader(WpMigrationRunner::make($builder, $adapter, new VersionTracker(self::VERSION)), 3, beforeUpgrade: $step);
    }

    private function assertAnotherRuns(WpSchemaUpgrader $upgrader): void
    {
        try {
            $upgrader->run();
            self::fail('Nobody was told that another one runs.');
        } catch (WpSchemaUpgradeRunningException $wpSchemaUpgradeRunningException) {
            self::assertStringContainsString('Nothing was applied', $wpSchemaUpgradeRunningException->getMessage());
        }
    }
}
