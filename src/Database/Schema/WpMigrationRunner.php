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
use Middag\WordPress\Persistence\VersionTracker;

/**
 * Migration runner for WordPress: the framework runner over the `dbDelta()`
 * adapter.
 *
 * `install()` creates the tables that are missing and is idempotent;
 * `upgrade()` adds the columns and indexes that the descriptors hold and the
 * database lacks, and never alters an existing column.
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
}
