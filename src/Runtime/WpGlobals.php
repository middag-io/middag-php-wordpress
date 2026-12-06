<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Runtime;

use LogicException;
use wpdb;

/**
 * Runtime factories over WordPress globals.
 *
 * The container holds the factory call, never a handle: a dumped container
 * reads `$wpdb` when a service first needs it, so no site value is written
 * into the dump.
 *
 * @internal
 */
final class WpGlobals
{
    private function __construct() {}

    /**
     * The `$wpdb` global.
     *
     * @throws LogicException before WordPress created it
     */
    public static function wpdb(): wpdb
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;

        if (!$wpdb instanceof wpdb) {
            throw new LogicException('The $wpdb global is not set: WordPress has not loaded its database layer.');
        }

        return $wpdb;
    }
}
