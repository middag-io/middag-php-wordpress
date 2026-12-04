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

/**
 * Shared check for names that are written into SQL text: a bare identifier of
 * at most 64 characters (the MySQL limit). Anything else is refused, never
 * escaped.
 *
 * @internal
 */
final class WpSqlIdentifier
{
    public const int MAX_LENGTH = 64;

    private function __construct() {}

    public static function isValid(string $name): bool
    {
        return \strlen($name) <= self::MAX_LENGTH && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) === 1;
    }

    /**
     * The name as it may be echoed in a message: ASCII only and cut at the
     * limit, so a huge or hostile name is never echoed whole.
     */
    public static function excerpt(string $name): string
    {
        $cut = substr($name, 0, self::MAX_LENGTH);
        $safe = preg_replace('/[^\x20-\x7E]/', '?', $cut) ?? '';

        return \strlen($name) > self::MAX_LENGTH ? $safe . '…' : $safe;
    }
}
