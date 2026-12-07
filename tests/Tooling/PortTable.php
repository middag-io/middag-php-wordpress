<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Tooling;

/**
 * Reads the table "Ports and their WordPress ends" of WP-006, its copy in
 * `API-STABILITY.md` and the class of each contract in the framework's own
 * `API-STABILITY.md` (section "Ports"), for the port tests.
 *
 * @internal
 */
final class PortTable
{
    public const string RECORD = 'docs/decisions/WP-006-ports-parity-and-promise.md';

    public const string RECORD_SECTION = 'Ports and their WordPress ends';

    public const string FRAMEWORK = 'vendor/middag-io/framework';

    public static function root(): string
    {
        return \dirname(__DIR__, 2);
    }

    public static function read(string $relative): string
    {
        $path = self::root() . '/' . $relative;

        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    /**
     * The text under the first heading named `$title`, up to the next heading
     * of the same or a higher level; null when no such heading exists.
     */
    public static function section(string $document, string $title): ?string
    {
        if (1 !== preg_match('/^(#{1,6}) ' . preg_quote($title, '/') . '[ \t]*$/m', $document, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        $level = \strlen($match[1][0]);
        $start = $match[0][1] + \strlen($match[0][0]);
        $rest = substr($document, $start);

        if (1 === preg_match('/^#{1,' . $level . '} /m', $rest, $next, PREG_OFFSET_CAPTURE)) {
            return substr($rest, 0, $next[0][1]);
        }

        return $rest;
    }

    /**
     * The numbered rows of a ports table, each with the class of the
     * `**Class X: ...**` heading above it.
     *
     * @return list<array{class: string, cells: list<string>}>
     */
    public static function rows(string $section): array
    {
        $rows = [];
        $class = '';

        foreach (preg_split('/\R/', $section) ?: [] as $line) {
            if (1 === preg_match('/^\*\*Class ([A-E])\b/', $line, $heading)) {
                $class = $heading[1];

                continue;
            }

            if (!str_starts_with($line, '|')) {
                continue;
            }

            $cells = self::cells($line);
            if (1 === preg_match('/^\d+$/', $cells[0] ?? '')) {
                $rows[] = ['class' => $class, 'cells' => $cells];
            }
        }

        return $rows;
    }

    /**
     * The rows of the table of WP-006.
     *
     * @return list<array{class: string, cells: list<string>}>
     */
    public static function recordRows(): array
    {
        $section = self::section(self::read(self::RECORD), self::RECORD_SECTION);

        return null === $section ? [] : self::rows($section);
    }

    /**
     * The cells of one table line, an escaped pipe kept inside its cell and
     * the whitespace of each cell collapsed.
     *
     * @return list<string>
     */
    public static function cells(string $line): array
    {
        $inner = trim(trim($line), '|');

        return array_map(
            static fn (string $cell): string => trim((string) preg_replace('/\s+/', ' ', $cell)),
            preg_split('/(?<!\\\)\|/', $inner) ?: [],
        );
    }

    /**
     * The short names of the types a cell writes in backticks:
     * `Http\Session\HostSessionStorage` and `Bus\WpRecurringProjection::plan()`
     * give `HostSessionStorage` and `WpRecurringProjection`.
     *
     * @return list<string>
     */
    public static function shortNames(string $cell): array
    {
        preg_match_all('/`([^`]+)`/', $cell, $matches);
        $names = [];

        foreach ($matches[1] as $code) {
            $name = preg_split('/::|\(|\s/', $code)[0] ?? '';
            $parts = explode('\\', $name);
            $short = end($parts);
            if (\is_string($short) && 1 === preg_match('/^[A-Z]\w*$/', $short)) {
                $names[] = $short;
            }
        }

        return $names;
    }

    /**
     * The class (A to E, or `-` for "not a host port") that the framework's
     * `API-STABILITY.md` gives each contract, keyed by its full name.
     *
     * @return array<string, string>
     */
    public static function frameworkClasses(): array
    {
        $section = self::section(self::read(self::FRAMEWORK . '/API-STABILITY.md'), 'Ports');
        $classes = [];

        foreach (preg_split('/\R/', (string) $section) ?: [] as $line) {
            if (!str_starts_with($line, '| `')) {
                continue;
            }

            $cells = self::cells($line);
            if (1 === preg_match('/^`([^`]+)`$/', $cells[0], $contract) && 1 === preg_match('/^([A-E]|-)$/', $cells[1] ?? '')) {
                $classes[ltrim($contract[1], '\\')] = $cells[1];
            }
        }

        return $classes;
    }
}
