<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Database;

use InvalidArgumentException;
use Middag\Framework\Database\Contract\SqlDialectInterface;

/**
 * SQL dialect for WordPress' `$wpdb` (MySQL / MariaDB).
 *
 * `$wpdb` exposes a prefixed, physical table namespace (`wp_`, `wp_2_`, …).
 * Unlike Moodle's `{tablename}` bracing, WordPress raw SQL uses fully-qualified
 * physical names, so {@see table()} returns the physical name from
 * {@see WpTableNames} for raw SQL. Everything else follows the idioms MySQL and
 * MariaDB share; the supported series of each are listed in API-STABILITY.md.
 *
 * Public surface: consumers instantiate it with the product's {@see WpTableNames}
 * and register it for the framework {@see SqlDialectInterface}.
 *
 * @api
 */
final readonly class WpdbSqlDialect implements SqlDialectInterface
{
    public function __construct(
        private WpTableNames $tables,
    ) {}

    public function table(string $logicalName): string
    {
        // WordPress has no brace syntax — return the physical, prefixed name.
        // A name that is not a bare identifier is refused by WpTableNames.
        return $this->tables->physical($logicalName);
    }

    /**
     * MySQL and MariaDB quoting, as Doctrine's MySQLPlatform does it: a
     * dot-separated name is quoted part by part, each part wrapped in
     * backticks with an inner backtick doubled. A NUL byte has no safe
     * encoding and is refused.
     *
     * @throws InvalidArgumentException when the name holds a NUL byte
     */
    public function quoteIdentifier(string $segment): string
    {
        if (str_contains($segment, "\0")) {
            throw new InvalidArgumentException('An identifier must not contain a NUL byte.');
        }

        $parts = array_map(
            static fn (string $part): string => '`' . str_replace('`', '``', $part) . '`',
            explode('.', $segment),
        );

        return implode('.', $parts);
    }

    public function inClause(array $values, string $prefix = 'p'): array
    {
        if ($values === []) {
            // Empty IN () is invalid SQL; emit a never-true predicate.
            return ['IN (NULL)', []];
        }

        $placeholders = [];
        $params = [];
        foreach (array_values($values) as $i => $value) {
            $name = $prefix . $i;
            $placeholders[] = ':' . $name;
            $params[$name] = $value;
        }

        return ['IN (' . implode(',', $placeholders) . ')', $params];
    }

    public function compareText(string $column): string
    {
        // MySQL compares TEXT/CLOB columns directly; no wrapper needed.
        return $column;
    }

    public function limitOffset(?int $limit, ?int $offset): string
    {
        if ($limit === null && $offset === null) {
            return '';
        }

        if ($offset === null) {
            return ' LIMIT ' . max(0, (int) $limit);
        }

        // MySQL needs a row-count when OFFSET is present without an explicit
        // LIMIT; use a large max-row sentinel.
        $count = $limit ?? PHP_INT_MAX;

        return sprintf(' LIMIT %d OFFSET %d', $count, max(0, $offset));
    }

    /**
     * The shared lock is `LOCK IN SHARE MODE`, which MySQL 8.0 and 8.4 and
     * MariaDB all accept; MariaDB does not accept `FOR SHARE`.
     */
    public function lockClause(string $mode): string
    {
        return match ($mode) {
            'update' => ' FOR UPDATE',
            'share' => ' LOCK IN SHARE MODE',
            default => '',
        };
    }

    public function upsertClause(array $uniqueBy, array $update): string
    {
        // MySQL ignores $uniqueBy (it keys off the table's unique/primary index)
        // and overwrites the listed columns with their inserted VALUES().
        // The names are written into SQL text: refuse, never escape.
        foreach ([...$uniqueBy, ...$update] as $column) {
            if (!WpSqlIdentifier::isValid($column)) {
                throw new InvalidArgumentException(sprintf('Column name "%s" must match [A-Za-z_][A-Za-z0-9_]{0,63}.', WpSqlIdentifier::excerpt($column)));
            }
        }

        if ($update === []) {
            // "DO NOTHING": no-op assignment keyed to the first conflicting col.
            $col = $this->quoteIdentifier($uniqueBy[0] ?? 'id');

            return sprintf(' ON DUPLICATE KEY UPDATE %s = %s', $col, $col);
        }

        $assignments = array_map(
            fn (string $column): string => sprintf('%1$s = VALUES(%1$s)', $this->quoteIdentifier($column)),
            $update,
        );

        return ' ON DUPLICATE KEY UPDATE ' . implode(', ', $assignments);
    }
}
