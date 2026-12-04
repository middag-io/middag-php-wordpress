<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Persistence;

use Middag\Framework\Database\Contract\VersionTrackerInterface;

/**
 * WordPress options-backed schema version tracker.
 *
 * The WordPress counterpart of the Moodle adapter's `get_config`-backed
 * tracker: each lib registers its own tracker with a distinct option name so
 * schema versions are stored independently (e.g. `acme_core_schema_version`,
 * `acme_billing_schema_version`).
 *
 * The option is written with `autoload = true`: `plugins_loaded` reads the
 * version on every request, so one query for all autoloaded options serves it.
 * An option is per site on multisite.
 *
 * @api
 */
class VersionTracker implements VersionTrackerInterface
{
    public function __construct(
        private readonly string $optionName,
    ) {}

    /**
     * Name of the option that holds the version.
     */
    public function optionName(): string
    {
        return $this->optionName;
    }

    public function getVersion(): int
    {
        return (int) get_option($this->optionName, 0);
    }

    public function setVersion(int $version): void
    {
        update_option($this->optionName, $version, true);
    }
}
