<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Diagnostics;

use Middag\WordPress\Bus\WpFailureTable;
use Middag\WordPress\Diagnostics\Contract\DiagnosticCheckInterface;
use Middag\WordPress\Diagnostics\Enum\CheckScope;
use wpdb;

/**
 * Reports a missing failure table in the boot report and in `doctor`
 * (WP-010, rule 22): without it every failed message is lost to a failing
 * insert.
 *
 * @internal
 */
final readonly class FailureTableCheck implements DiagnosticCheckInterface
{
    public const string NAME = 'failure-table';

    public function __construct(
        private wpdb $wpdb,
        private string $table,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function scope(): CheckScope
    {
        return CheckScope::Boot;
    }

    public function run(): CheckResult
    {
        $name = WpFailureTable::name($this->wpdb, $this->table);
        $found = $this->wpdb->get_var($this->wpdb->prepare('SHOW TABLES LIKE %s', $this->wpdb->esc_like($name)));

        return strtolower((string) $found) === strtolower($name)
            ? CheckResult::pass(self::NAME, sprintf('The failure table %s exists.', $name))
            : CheckResult::fail(self::NAME, sprintf('The failure table %s is missing: run the schema step (WpSchemaUpgrader::forPlugin()) so failed messages are kept.', $name));
    }
}
