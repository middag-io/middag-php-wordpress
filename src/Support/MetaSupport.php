<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Support;

/**
 * Boundary seam over the generic WordPress Metadata API (`get_metadata()` and
 * friends) — covers every meta type (`post`, `user`, `term`, `comment`) with
 * one surface. The Domain repositories keep their typed post/user helpers;
 * this is the escape hatch for the rest. No-ops outside a WP runtime.
 *
 * @api
 */
final class MetaSupport
{
    /**
     * @param 'comment'|'post'|'term'|'user' $type
     */
    public static function get(string $type, int $objectId, string $key, bool $single = true): mixed
    {
        if (!\function_exists('get_metadata')) {
            // @codeCoverageIgnoreStart
            return $single ? '' : [];
            // @codeCoverageIgnoreEnd
        }

        return get_metadata($type, $objectId, $key, $single);
    }

    /**
     * @param 'comment'|'post'|'term'|'user' $type
     */
    public static function update(string $type, int $objectId, string $key, mixed $value): bool
    {
        if (!\function_exists('update_metadata')) {
            // @codeCoverageIgnoreStart
            return false;
            // @codeCoverageIgnoreEnd
        }

        // update_metadata() returns the new meta ID (int) when the key is new,
        // true on update and false on failure or an unchanged value.
        return (bool) update_metadata($type, $objectId, $key, $value);
    }

    /**
     * @param 'comment'|'post'|'term'|'user' $type
     * @param int<0, max>                    $objectId
     */
    public static function delete(string $type, int $objectId, string $key, mixed $value = ''): bool
    {
        if (!\function_exists('delete_metadata')) {
            // @codeCoverageIgnoreStart
            return false;
            // @codeCoverageIgnoreEnd
        }

        return delete_metadata($type, $objectId, $key, $value);
    }
}
