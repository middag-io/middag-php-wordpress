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

use Middag\Framework\Database\Contract\VersionTrackerInterface;
use Middag\Framework\Database\Schema\MigrationRunner;
use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\WordPress\Persistence\VersionTracker;
use Middag\WordPress\Support\CacheSupport;

/**
 * Migration runner for WordPress: the framework runner over the `dbDelta()`
 * adapter.
 *
 * `install()` creates the tables that are missing and is idempotent;
 * `upgrade()` adds the columns and indexes that the descriptors hold and the
 * database lacks, and never alters an existing column.
 *
 * Both fail closed: before they apply anything, every existing table is
 * compared with its declaration, and a type or default change of an existing
 * column throws a `MiddagPersistenceException` naming the column. The change
 * is never skipped, so the caller does not store the new schema version; the
 * plugin applies it in `WpKernel::beforeSchemaUpgrade()`, which
 * {@see WpSchemaUpgrader} runs before the runner.
 *
 * @api
 */
final class WpMigrationRunner extends MigrationRunner
{
    public static function make(
        SchemaBuilder $builder,
        WpDbDeltaSchemaBuilderAdapter $adapter,
        VersionTrackerInterface $tracker,
    ): self {
        return new self($builder, $adapter, $tracker);
    }

    public function install(): void
    {
        $this->assertExistingTablesUnaltered();
        parent::install();
    }

    public function upgrade(int $oldVersion): void
    {
        $this->assertExistingTablesUnaltered();
        parent::upgrade($oldVersion);
        $this->widenExistingTables();
    }

    /**
     * Whether a declared table already exists, as on an install over the
     * tables of an earlier version whose version option is gone.
     *
     * @internal its one caller is {@see WpSchemaUpgrader}
     */
    public function hasExistingTables(): bool
    {
        foreach ($this->builder->all() as $descriptor) {
            if ($this->adapter->tableExists((string) $descriptor['name'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The stored version as the database holds it. WordPress reads the
     * autoloaded options once per request, so a request that loaded them before
     * another one finished its upgrade would still read the old version.
     *
     * @internal its one caller is {@see WpSchemaUpgrader}
     */
    public function freshInstalledVersion(): int
    {
        if ($this->tracker instanceof VersionTracker) {
            foreach (['alloptions', 'notoptions', $this->tracker->optionName()] as $key) {
                CacheSupport::delete($key, 'options');
            }
        }

        return $this->getInstalledVersion();
    }

    /**
     * Name of the option that serialises runs of this schema: the version
     * option plus `_lock`, or, for a tracker that is not option-backed, a name
     * derived from the table names.
     */
    public function lockOptionName(): string
    {
        if ($this->tracker instanceof VersionTracker) {
            return $this->tracker->optionName() . '_lock';
        }

        return 'middaglib_schema_' . substr(md5(implode(',', $this->builder->tables())), 0, 12) . '_lock';
    }

    /**
     * A text or blob column the declaration makes larger is widened, even
     * when nothing else of its table changes.
     */
    private function widenExistingTables(): void
    {
        if (!$this->adapter instanceof WpDbDeltaSchemaBuilderAdapter) {
            return;
        }

        foreach ($this->builder->all() as $descriptor) {
            $table = (string) $descriptor['name'];

            if ($this->adapter->tableExists($table)) {
                $this->adapter->widen($table);
            }
        }
    }

    /**
     * @throws MiddagPersistenceException when an existing column differs from its declaration
     */
    private function assertExistingTablesUnaltered(): void
    {
        if (!$this->adapter instanceof WpDbDeltaSchemaBuilderAdapter) {
            return;
        }

        foreach ($this->builder->all() as $descriptor) {
            $table = (string) $descriptor['name'];

            if ($this->adapter->tableExists($table)) {
                $this->adapter->assertUnaltered($table);
            }
        }
    }
}
