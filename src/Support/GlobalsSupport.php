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

use Middag\WordPress\Database\WpdbConnectionAdapter;
use wpdb;

/**
 * Safe access to the WordPress superglobals the adapter depends on.
 *
 * Normalizes how the bootstrap resolves `$GLOBALS['wpdb']`: a single typed
 * accessor that returns null when the global is missing or not a wpdb instance,
 * instead of scattering `isset($GLOBALS['wpdb'])` checks across the container.
 *
 * A plugin calls it where it needs the `$wpdb` object itself, such as in its
 * uninstall. To read and write its own tables it asks for the framework's
 * connection, which is {@see WpdbConnectionAdapter} here.
 *
 * @api
 */
final class GlobalsSupport
{
    /**
     * The active `$wpdb` instance, or null when it has not been initialized.
     *
     * @api
     */
    public static function wpdb(): ?wpdb
    {
        $candidate = $GLOBALS['wpdb'] ?? null;

        return $candidate instanceof wpdb ? $candidate : null;
    }
}
