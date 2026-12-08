<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Database\Schema;

use Closure;
use InvalidArgumentException;
use LogicException;
use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\WordPress\Bus\WpFailureTable;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Persistence\VersionTracker;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Support\CacheSupport;
use wpdb;

/**
 * Brings the plugin's tables to a target schema version.
 *
 * `isBehind()` is a cheap check of the stored version against the target.
 * `run()` takes a lock first (`add_option()` of the lock option, which is
 * atomic; a lock older than 120 seconds is replaced), installs when the stored
 * version is 0, upgrades when it is lower, and sets the version last. A request
 * that does not get the lock returns, and the next request retries. A failure
 * leaves the stored version unchanged, so the next request retries the
 * idempotent step, and the lock is always released.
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
     *
     * @throws InvalidArgumentException when the target is lower than 1, or a failure table is given without `$wpdb`
     */
    public function __construct(
        private WpMigrationRunner $runner,
        private int $targetVersion,
        private ?string $failureTable = null,
        private ?wpdb $wpdb = null,
        private ?Closure $beforeUpgrade = null,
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
            ? static function (int $from, int $to) use ($beforeUpgrade, $wpdb, $tables): void {
                $beforeUpgrade($from, $to, new WpdbConnectionAdapter($wpdb, $tables));
            }
        : null;

        return new self($runner, $options->schemaVersion, $options->failureTable, $wpdb, $step);
    }

    /**
     * Whether the stored version is lower than the target.
     */
    public function isBehind(): bool
    {
        return $this->runner->getInstalledVersion() < $this->targetVersion;
    }

    public function run(): void
    {
        $lock = $this->runner->lockOptionName();
        $held = $this->acquire($lock);

        if ($held === null) {
            return;
        }

        try {
            // Another request may have finished while this one waited.
            $stored = $this->runner->getInstalledVersion();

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
            $this->release($lock, $held);
        }
    }

    /**
     * Create the messenger's failure table when it is missing, whatever the
     * stored version: the uninstall drops it and may keep the version (the
     * plugin's data stays unless the plugin purges it), so a reinstall that
     * is not behind still gets it. `dbDelta()` is idempotent. The activation
     * calls it; the boot does not.
     */
    public function ensureFailureTable(): void
    {
        $this->createFailureTable();
    }

    /**
     * The failure table of the messenger, with the schema: `dbDelta()` is
     * idempotent, so an upgrade runs it again.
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

        dbDelta(WpFailureTable::createSql($this->wpdb, $this->failureTable));
    }

    /**
     * The lock's value, `<time>|<token>`, when this request took it; null
     * when another request holds a fresh one.
     */
    private function acquire(string $lock): ?string
    {
        $held = time() . '|' . bin2hex(random_bytes(8));

        if (add_option($lock, $held, '', false)) {
            return $held;
        }

        if (time() - (int) get_option($lock, 0) <= self::LOCK_TIMEOUT) {
            return null;
        }

        // A stale lock: replace it. add_option() stays the arbiter, so two
        // requests that see the stale lock cannot both take it.
        delete_option($lock);

        $retaken = time() . '|' . bin2hex(random_bytes(8));

        return add_option($lock, $retaken, '', false) ? $retaken : null;
    }

    /**
     * Release the lock only while it is still this request's. A run that
     * outlived the timeout lost the lock to another request, whose lock
     * stays. With `$wpdb` the delete matches the value in one statement.
     */
    private function release(string $lock, string $held): void
    {
        $wpdb = $this->wpdb ?? ($GLOBALS['wpdb'] ?? null);

        if ($wpdb instanceof wpdb) {
            $deleted = $wpdb->delete($wpdb->options, ['option_name' => $lock, 'option_value' => $held]);
            CacheSupport::delete($lock, 'options');

            if ($deleted !== false) {
                return;
            }
        }

        CacheSupport::delete($lock, 'options');

        if (get_option($lock) === $held) {
            delete_option($lock);
        }
    }
}
