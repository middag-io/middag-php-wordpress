<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Database\Schema;

use Closure;
use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\WordPress\Database\Schema\WpDbDeltaSchemaBuilderAdapter;
use Middag\WordPress\Database\Schema\WpMigrationRunner;
use Middag\WordPress\Database\Schema\WpSchemaUpgrader;
use Middag\WordPress\Database\Schema\WpSchemaUpgradeRunningException;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Persistence\VersionTracker;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use wpdb;

/**
 * The lock of the schema upgrade against a second request.
 *
 * The other request is a second database connection. It writes at the exact
 * point of the race: right before a statement of this request reaches the
 * server.
 *
 * @internal
 */
final class SchemaUpgradeLockTest extends TestCase
{
    private const string VERSION = 'middaglib_lock_schema_version';

    private const string LOCK = 'middaglib_lock_schema_version_lock';

    private wpdb $wpdb;

    private wpdb $other;

    private ?Closure $filter = null;

    private int $runs = 0;

    protected function setUp(): void
    {
        $this->wpdb = $GLOBALS['wpdb'];
        $this->other = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $this->other->set_prefix($this->wpdb->prefix);

        delete_option(self::LOCK);
        update_option(self::VERSION, 1, true);
        self::assertSame(1, (int) get_option(self::VERSION));
    }

    protected function tearDown(): void
    {
        if ($this->filter instanceof Closure) {
            remove_filter('query', $this->filter);
        }

        $this->wpdb->query("DELETE FROM `{$this->wpdb->options}` WHERE option_name LIKE 'middaglib\\_lock\\_schema%'");
        wp_cache_flush();
        // prepare() of the second connection registered this filter.
        remove_filter('query', [$this->other, 'remove_placeholder_escape'], 0);
        $this->other->close();
    }

    #[Test]
    public function aLockWrittenByAnotherRequestAtTheSameTimeIsRespected(): void
    {
        $held = time() . '|other';
        $this->before('INSERT', fn (): mixed => $this->writeOtherLock($held));

        $this->assertAnotherRuns($this->upgrader());

        self::assertSame(0, $this->runs, 'the other request holds the lock');
        self::assertSame($held, $this->storedLock());
        self::assertSame('1', $this->stored(self::VERSION));
    }

    #[Test]
    public function whoFindsTheLockTakenAndTheUpgradeDoneGoesOn(): void
    {
        $this->before('INSERT', function (): void {
            $this->writeOtherLock(time() . '|other');
            $this->other->update($this->other->options, ['option_value' => '2'], ['option_name' => self::VERSION]);
        });

        $this->upgrader()->run();

        self::assertSame(0, $this->runs);
    }

    #[Test]
    public function aStaleLockTakenOverByAnotherRequestIsRespected(): void
    {
        $held = time() . '|other';
        $this->writeOtherLock((time() - 600) . '|dead');
        $this->before('DELETE', fn (): mixed => $this->writeOtherLock($held));

        $this->assertAnotherRuns($this->upgrader());

        self::assertSame(0, $this->runs, 'the other request took the stale lock first');
        self::assertSame($held, $this->storedLock());
        self::assertSame('1', $this->stored(self::VERSION));
    }

    #[Test]
    public function aStaleLockOfADeadRequestIsReplaced(): void
    {
        $this->writeOtherLock((time() - 600) . '|dead');

        $this->upgrader()->run();

        self::assertSame(1, $this->runs);
        self::assertNull($this->storedLock());
        self::assertSame('2', $this->stored(self::VERSION));
    }

    #[Test]
    public function anOldLockOfARequestThatStillRunsIsRespected(): void
    {
        // The other request runs one statement for longer than the timeout:
        // its row is old, and its connection is alive.
        $running = $this->upgrader(function (): void {
            ++$this->runs;
            $held = (time() - 600) . '|running';
            $this->writeOtherLock($held);

            $this->assertAnotherRuns($this->upgrader(wpdb: $this->other));

            self::assertSame($held, $this->storedLock(), 'the lock of the request that runs stays');
        });

        $running->run();

        self::assertSame(1, $this->runs, 'the second request ran the same upgrade at the same time');
        self::assertSame('2', $this->stored(self::VERSION));
    }

    #[Test]
    public function theNamedLockCarriesTheDatabaseAndTheTablePrefix(): void
    {
        $lock = fn (string $table): string => 'middaglib_' . substr(hash('sha256', DB_NAME . '.' . $table . '.' . self::LOCK), 0, 40);
        $held = null;

        $this->upgrader(function () use ($lock, &$held): void {
            $held = [
                $this->other->get_var($this->other->prepare('SELECT IS_FREE_LOCK(%s)', $lock($this->wpdb->options))),
                $this->other->get_var($this->other->prepare('SELECT IS_FREE_LOCK(%s)', $lock('other_' . $this->wpdb->options))),
            ];
        })->run();

        self::assertSame(['0', '1'], $held, 'held for this site, free for another one of the same server');
        self::assertSame('1', $this->other->get_var($this->other->prepare('SELECT IS_FREE_LOCK(%s)', $lock($this->wpdb->options))), 'released after the run');
    }

    #[Test]
    public function aRowDeletedByHandDoesNotLetASecondRequestIn(): void
    {
        $running = $this->upgrader(function (): void {
            ++$this->runs;
            $this->other->delete($this->other->options, ['option_name' => self::LOCK]);

            $this->assertAnotherRuns($this->upgrader(wpdb: $this->other));

            self::assertNull($this->storedLock(), 'the second request left no row behind');
        });

        $running->run();

        self::assertSame(1, $this->runs);
    }

    #[Test]
    public function aLockIsFreeAgainWhenTheConnectionOfItsRequestEnds(): void
    {
        $dead = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $dead->set_prefix($this->wpdb->prefix);

        // The upgrade of the dead request, cut before its release.
        $upgrader = $this->upgrader(static fn (): null => null, $dead);
        (new ReflectionMethod($upgrader, 'acquire'))->invoke($upgrader, $dead, self::LOCK);
        $this->other->update($this->other->options, ['option_value' => (time() - 600) . '|dead'], ['option_name' => self::LOCK]);

        $this->assertAnotherRuns($this->upgrader());
        self::assertSame(0, $this->runs, 'its connection is still there');

        remove_filter('query', [$dead, 'remove_placeholder_escape'], 0);
        $dead->close();
        usleep(200_000);

        $this->upgrader()->run();
        self::assertSame(1, $this->runs, 'the next request takes the abandoned lock');
        self::assertSame('2', $this->stored(self::VERSION));
    }

    #[Test]
    public function aFailureTableTheDatabaseRefusesFailsTheUpgradeAndTheNextOneCreatesIt(): void
    {
        $table = 'middaglib_lock_messenger_failures';
        $refuse = static fn (string $query): string => str_contains($query, 'CREATE TABLE') && str_contains($query, $table) ? 'CREATE TABLE refused (' : $query;
        add_filter('query', $refuse);
        $suppressed = $this->wpdb->suppress_errors(true);

        try {
            $this->upgrader(wpdb: $this->wpdb, failureTable: $table)->run();
            self::fail('dbDelta() reports no failure, so the upgrade has to.');
        } catch (MiddagPersistenceException $exception) {
            self::assertStringContainsString($table . ' was not created: The database refused it, with the error 1064 (SQLSTATE 42000).', $exception->getMessage());
        } finally {
            remove_filter('query', $refuse);
            $this->wpdb->suppress_errors($suppressed);
        }

        self::assertSame('1', $this->stored(self::VERSION), 'the version stays');
        self::assertNull($this->storedLock());

        try {
            $this->upgrader(wpdb: $this->wpdb, failureTable: $table)->run();
            self::assertSame('2', $this->stored(self::VERSION));
        } finally {
            $this->wpdb->query("DROP TABLE IF EXISTS `{$this->wpdb->prefix}{$table}`");
        }
    }

    #[Test]
    public function aServerThatKeepsTheNameInLowerCaseHasTheTable(): void
    {
        // As with lower_case_table_names = 1 and a prefix in capital letters.
        $table = 'middaglib_lock_messenger_failures';
        $prefix = $this->wpdb->prefix;
        $this->wpdb->prefix = 'WPCASE_';
        $lower = static fn (string $query): string => str_replace('WPCASE', 'wpcase', $query);
        add_filter('query', $lower);

        try {
            $this->upgrader(wpdb: $this->wpdb, failureTable: $table)->run();
            self::assertSame('2', $this->stored(self::VERSION));
        } finally {
            $this->wpdb->query("DROP TABLE IF EXISTS `{$this->wpdb->prefix}{$table}`");
            remove_filter('query', $lower);
            $this->wpdb->prefix = $prefix;
        }
    }

    #[Test]
    public function anUpgradeAnotherRequestFinishedIsNotRunAgain(): void
    {
        // This request loaded version 1 in setUp(); the other one ends its upgrade now.
        $this->other->update($this->other->options, ['option_value' => '2'], ['option_name' => self::VERSION]);
        self::assertSame(1, (int) get_option(self::VERSION), 'the cache of this request is stale');

        $this->upgrader()->run();

        self::assertSame(0, $this->runs, 'the upgrade ran a second time');
        self::assertNull($this->storedLock());
        self::assertSame('2', $this->stored(self::VERSION));
    }

    private function upgrader(?Closure $step = null, ?wpdb $wpdb = null, ?string $failureTable = null): WpSchemaUpgrader
    {
        $builder = new SchemaBuilder();
        $adapter = new WpDbDeltaSchemaBuilderAdapter($this->wpdb, new WpTableNames($this->wpdb, 'middaglib_lock_'), $builder);

        return new WpSchemaUpgrader(
            WpMigrationRunner::make($builder, $adapter, new VersionTracker(self::VERSION)),
            2,
            failureTable: $failureTable,
            wpdb: $wpdb,
            beforeUpgrade: $step ?? function (): void {
                ++$this->runs;
            },
        );
    }

    /**
     * Runs `$action` once, right before the first `$verb` on the lock's row.
     */
    private function before(string $verb, Closure $action): void
    {
        $done = false;
        $this->filter = static function (string $query) use ($verb, $action, &$done): string {
            if (!$done && str_starts_with(ltrim($query), $verb) && str_contains($query, self::LOCK)) {
                $done = true;
                $action();
            }

            return $query;
        };
        add_filter('query', $this->filter);
    }

    private function writeOtherLock(string $value): bool|int
    {
        return $this->other->replace($this->other->options, ['option_name' => self::LOCK, 'option_value' => $value, 'autoload' => 'no']);
    }

    private function storedLock(): ?string
    {
        return $this->stored(self::LOCK);
    }

    private function stored(string $option): ?string
    {
        return $this->other->get_var($this->other->prepare("SELECT option_value FROM `{$this->other->options}` WHERE option_name = %s", $option));
    }

    private function assertAnotherRuns(WpSchemaUpgrader $upgrader): void
    {
        try {
            $upgrader->run();
            self::fail('Nobody was told that another one runs.');
        } catch (WpSchemaUpgradeRunningException) {
            // Whoever deploys knows that nothing was applied here.
        }
    }
}
