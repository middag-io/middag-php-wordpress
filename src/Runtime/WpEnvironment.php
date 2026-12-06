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
 * The WordPress end of the framework's environment hint.
 *
 * {@see hint()} returns `wp_get_environment_type()` as WordPress reports it.
 * The adapter keeps no mapping table: the framework maps the raw value
 * (`local`, `development`, `staging`, `production`) to its own names after
 * `PHPUNIT_TEST`, `MIDDAG_ENV` and `APP_ENV`. Boot step 1 hands the value to
 * `Environment::reportHostHint()`.
 *
 * @internal
 */
final class WpEnvironment
{
    private function __construct() {}

    /**
     * WordPress's environment type, unmapped; null before WordPress loaded the
     * function.
     */
    public static function hint(): ?string
    {
        return \function_exists('wp_get_environment_type') ? wp_get_environment_type() : null;
    }
}
