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

/**
 * The one debug decision of the library.
 *
 * `enabled` is true only when `WP_DEBUG` is defined and is exactly boolean
 * `true`. `displayEnabled` is true only when `enabled` is true and either
 * `WP_DEBUG_DISPLAY === true`, or it is `null`/undefined and PHP's
 * `display_errors` is truthy. `WP_DEBUG_DISPLAY` alone never turns anything on,
 * and the WordPress environment type is never a debug switch.
 *
 * @api
 */
final readonly class WpDebug
{
    public bool $displayEnabled;

    public function __construct(public bool $enabled, bool $displayEnabled)
    {
        // Display is a refinement of debug: it can never be on while debug is off.
        $this->displayEnabled = $enabled && $displayEnabled;
    }

    /**
     * Reads the WordPress constants and the INI at call time (never compiled into a container dump).
     */
    public static function fromConstants(): self
    {
        $enabled = \defined('WP_DEBUG') && \constant('WP_DEBUG') === true;

        if (!$enabled) {
            return new self(false, false);
        }

        $display = \defined('WP_DEBUG_DISPLAY') ? \constant('WP_DEBUG_DISPLAY') : null;

        if ($display === true) {
            return new self(true, true);
        }

        if ($display === null) {
            return new self(true, self::iniDisplayErrors());
        }

        return new self(true, false);
    }

    private static function iniDisplayErrors(): bool
    {
        $value = ini_get('display_errors');

        if ($value === false) {
            return false;
        }

        return !\in_array(strtolower(trim($value)), ['', '0', 'off', 'false', 'no', 'none', 'stderr'], true);
    }
}
