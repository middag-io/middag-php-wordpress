<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Database\Schema;

use Closure;
use InvalidArgumentException;
use LogicException;
use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\WordPress\Bus\WpFailureTable;
use Middag\WordPress\Database\DdlGuard;
use Middag\WordPress\Database\WpDatabaseError;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpNamedLock;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Exception\WpTransactionOpenException;
use Middag\WordPress\Persistence\VersionTracker;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Support\CacheSupport;
use Middag\WordPress\Support\GlobalsSupport;
use wpdb;

/**
 * Brings the plugin's tables to a target schema version.
 *
 * `isBehind()` is a cheap check of the stored version against the target.
 * `run()` takes a lock first (one row of the options table, written with
 * `INSERT IGNORE`, so the database lets one request through; a lock older than
 * 120 seconds is replaced when its request is gone, never while it still runs,
 * however long a statement takes), reads the stored version again past the object
 * cache, installs when it is 0, upgrades when it is lower, and sets the version
 * last. A request that does not get the lock throws
 * {@see WpSchemaUpgradeRunningException}, unless the other one finished
 * meanwhile. A failure leaves the stored version unchanged, so the next request
 * retries the idempotent step, and the lock is always released.
 *
 * @api
 */
final readonly class WpSchemaUpgrader
{
    private const int LOCK_TIMEOUT = 120;

    /**
     * @param int                          $targetVersion schema version to reach, 1 or more
     * @param null|string                  $failureTable  the plugin's failure table, created with the schema (WP-010)
     * @param null|wpdb                    $wpdb          the connection that creates the failure table; required with `$failureTable`
     * @param null|Closure(int, int): void $beforeUpgrade the plugin's own step of an upgrade, with the stored and the target version: it runs inside the lock, before the runner compares and applies anything, and never on an install
     * @param string                       $tablePrefix   the prefix of the plugin's tables, by which its uninstall is known
     *
     * @throws InvalidArgumentException when the target is lower than 1, or a failure table is given without `$wpdb`
     */
    public function __construct(
        private WpMigrationRunner $runner,
        private int $targetVersion,
        private ?string $failureTable = null,
        private ?wpdb $wpdb = null,
        private ?Closure $beforeUpgrade = null,
        private string $tablePrefix = '',
    ) {
        if ($targetVersion < 1) {
            throw new InvalidArgumentException(sprintf('Schema target version must be 1 or more, %d given.', $targetVersion));
        }

        if ($failureTable !== null && !$wpdb instanceof wpdb) {
            throw new InvalidArgumentException('A failure table needs the $wpdb that creates it; without it the table would be skipped silently.');
        }
    }

    /**
     * Builds the whole chain of the plugin with plain objects and no
     * container: the table names, the schema of `$schemaClasses`, the
     * `dbDelta()` adapter, the version tracker and the runner. It is what the
     * activation and the boot run, so neither needs the container.
     *
     * @param list<class-string>                                  $schemaClasses classes carrying the schema attributes
     * @param null|Closure(int, int, WpdbConnectionAdapter): void $beforeUpgrade the plugin's own step of an upgrade ({@see WpKernel::beforeSchemaUpgrade()}), with the stored and the target version and a connection over the plugin's tables
     *
     * @throws LogicException           when `$wpdb` is not loaded
     * @throws InvalidArgumentException when the plugin has no tables (`schemaVersion` 0)
     */
    public static function forPlugin(WpPluginOptions $options, array $schemaClasses, ?Closure $beforeUpgrade = null): self
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;

        if (!$wpdb instanceof wpdb) {
            throw new LogicException('The schema upgrader needs the global $wpdb.');
        }

        $tables = new WpTableNames($wpdb, $options->tablePrefix);
        $builder = (new SchemaBuilder())->loadFromClasses($schemaClasses);
        $runner = WpMigrationRunner::make(
            $builder,
            new WpDbDeltaSchemaBuilderAdapter($wpdb, $tables, $builder),
            new VersionTracker($options->versionOption()),
        );

        $step = $beforeUpgrade instanceof Closure
            ? static function (int $from, int $to) use ($beforeUpgrade, $wpdb, $tables, $options): void {
                $beforeUpgrade($from, $to, new WpdbConnectionAdapter($wpdb, $tables, null, $options->componentName));
            }
        : null;

        return new self($runner, $options->schemaVersion, $options->failureTable, $wpdb, $step, $options->tablePrefix);
    }

    /**
     * Whether the stored version is lower than the target.
     */
    public function isBehind(): bool
    {
        return $this->runner->getInstalledVersion() < $this->targetVersion;
    }

    /**
     * @throws WpSchemaUpgradeRunningException when another request or command runs this upgrade now: nothing was applied
     * @throws WpTransactionOpenException      when a transaction is open, of this plugin or of another one: refused before the lock (`nothingDone`), or at a table when the plugin's own step left one open
     * @throws LogicException                  when `$wpdb` is not loaded: without it no lock can be taken
     */
    public function run(): void
    {
        $wpdb = $this->wpdb ?? GlobalsSupport::wpdb();

        if (!$wpdb instanceof wpdb) {
            throw new LogicException('The schema upgrader needs the global $wpdb.');
        }

        // Before the lock, so a refused upgrade changed no table and holds no lock.
        DdlGuard::look($wpdb, $this->tablePrefix, 'The upgrade of the tables', true);

        $lock = $this->runner->lockOptionName();
        $held = $this->acquire($wpdb, $lock);

        if ($held === null) {
            // The other one may have finished meanwhile.
            if ($this->runner->freshInstalledVersion() >= $this->targetVersion) {
                return;
            }

            throw new WpSchemaUpgradeRunningException();
        }

        try {
            // Another request may have finished since this one loaded its
            // options: the version comes from the database, not from the cache.
            $stored = $this->runner->freshInstalledVersion();

            if ($stored >= $this->targetVersion) {
                return;
            }

            // The plugin's own step first: a type or default change of an
            // existing column, which the runner refuses, is applied here. On
            // an install it runs only over tables that already exist (a
            // version option deleted by hand, tables of an older plugin),
            // with 0 as the version they are from.
            if ($this->beforeUpgrade instanceof Closure && ($stored > 0 || $this->runner->hasExistingTables())) {
                ($this->beforeUpgrade)($stored, $this->targetVersion);
            }

            if ($stored === 0) {
                $this->runner->install();
            } else {
                $this->runner->upgrade($stored);
            }

            $this->createFailureTable();

            $this->runner->setInstalledVersion($this->targetVersion);
        } finally {
            $this->release($wpdb, $lock, $held);
        }
    }

    /**
     * Create the messenger's failure table when it is missing, whatever the
     * stored version: the uninstall drops it and may keep the version (the
     * plugin's data stays unless the plugin purges it), so a reinstall that
     * is not behind still gets it. `dbDelta()` is idempotent. The activation
     * calls it; the boot does not.
     *
     * @throws MiddagPersistenceException when the table could not be created
     */
    public function ensureFailureTable(): void
    {
        $this->createFailureTable();
    }

    /**
     * The failure table of the messenger, with the schema: `dbDelta()` is
     * idempotent, so an upgrade runs it again.
     *
     * @throws MiddagPersistenceException when the table is not there afterwards: the version is then not stored, and the next request tries again
     */
    private function createFailureTable(): void
    {
        if ($this->failureTable === null || !$this->wpdb instanceof wpdb) {
            return;
        }

        if (!function_exists('dbDelta')) {
            if (!defined('ABSPATH')) {
                throw new LogicException('WordPress is not loaded: ABSPATH is not defined.');
            }

            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }

        $name = WpFailureTable::name($this->wpdb, $this->failureTable);
        DdlGuard::look($this->wpdb, $this->tablePrefix, sprintf('The change of the table %s', $name));
        dbDelta(WpFailureTable::createSql($this->wpdb, $this->failureTable));
        $error = $this->wpdb->last_error === '' ? '.' : ': ' . WpDatabaseError::text($this->wpdb);

        // dbDelta() reports no failure: the table itself is the answer.
        // A server with lower_case_table_names keeps the name in lower case.
        if (strtolower((string) $this->wpdb->get_var($this->wpdb->prepare('SHOW TABLES LIKE %s', $this->wpdb->esc_like($name)))) !== strtolower($name) && !$this->isTemporary($name)) {
            throw new MiddagPersistenceException(sprintf('The failure table %s was not created%s', $name, $error));
        }
    }

    /**
     * Whether the table is there for this connection only. `SHOW TABLES` has no
     * temporary table, and a test of `WP_UnitTestCase` turns every `CREATE TABLE`
     * into one.
     */
    private function isTemporary(string $name): bool
    {
        if (!$this->wpdb instanceof wpdb) {
            return false;
        }

        $suppressed = $this->wpdb->suppress_errors(true);

        try {
            return (array) $this->wpdb->get_results("SHOW COLUMNS FROM `{$name}`") !== [];
        } finally {
            $this->wpdb->suppress_errors($suppressed);
        }
    }

    /**
     * The lock's value, `<time>|<token>`, when this request took it; null
     * when another request holds a fresh one.
     *
     * `add_option()` cannot be the arbiter: it writes with `ON DUPLICATE KEY
     * UPDATE`, which succeeds for two requests that insert at the same time.
     */
    private function acquire(wpdb $wpdb, string $lock): ?string
    {
        $held = $this->insertLock($wpdb, $lock);

        if ($held !== null) {
            if ($this->markRunning($wpdb, $lock)) {
                return $held;
            }

            // The row was deleted by hand while its request still runs.
            $wpdb->delete($wpdb->options, ['option_name' => $lock, 'option_value' => $held]);

            return null;
        }

        $taken = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s", $lock));

        // No row: the holder released it just now. The next request retries.
        if ($taken === null || time() - (int) $taken <= self::LOCK_TIMEOUT) {
            return null;
        }

        // The request that wrote an old lock may still run a long statement.
        if (!$this->markRunning($wpdb, $lock)) {
            return null;
        }

        // A stale lock, of a request that died: only the request whose delete
        // removes that exact row goes on to insert its own.
        $held = $wpdb->delete($wpdb->options, ['option_name' => $lock, 'option_value' => $taken]) === 1
            ? $this->insertLock($wpdb, $lock)
            : null;

        if ($held === null) {
            $this->markEnded($wpdb, $lock);
        }

        return $held;
    }

    /**
     * Take the database's named lock of this upgrade, without waiting. The
     * server keeps it while the connection lives, a long `ALTER TABLE`
     * included, and frees it when the request dies, so it tells a request that
     * still runs from an abandoned row.
     *
     * False only when another connection holds it. A database with no named
     * locks answers no value: there, the age of the row decides alone.
     */
    private function markRunning(wpdb $wpdb, string $lock): bool
    {
        return (new WpNamedLock($wpdb, $lock))->take() !== false;
    }

    private function markEnded(wpdb $wpdb, string $lock): void
    {
        (new WpNamedLock($wpdb, $lock))->release();
    }

    /**
     * The value written when the row is new; null when a row was there.
     */
    private function insertLock(wpdb $wpdb, string $lock): ?string
    {
        $held = time() . '|' . bin2hex(random_bytes(8));
        $sql = $wpdb->prepare(
            "INSERT IGNORE INTO `{$wpdb->options}` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'no')",
            $lock,
            $held,
        );

        // prepare() answers null when it refuses the query; query() never sees it.
        return \is_string($sql) && $wpdb->query($sql) === 1 ? $held : null;
    }

    /**
     * Release the lock only while it is still this request's: the delete
     * matches the value in one statement. A run whose connection dropped may
     * have lost the lock to another request, whose lock stays.
     */
    private function release(wpdb $wpdb, string $lock, string $held): void
    {
        $wpdb->delete($wpdb->options, ['option_name' => $lock, 'option_value' => $held]);
        CacheSupport::delete($lock, 'options');
        $this->markEnded($wpdb, $lock);
    }
}
