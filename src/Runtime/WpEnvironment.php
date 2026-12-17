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

use Middag\Framework\Http\Routing\RouteEnvironment;
use Middag\Framework\Shared\Util\Environment;

/**
 * The WordPress end of the framework's environment hint.
 *
 * {@see hint()} returns `wp_get_environment_type()` as WordPress reports it.
 * The adapter keeps no mapping table: the framework maps the raw value
 * (`local`, `development`, `staging`, `production`) to its own names after
 * `PHPUNIT_TEST`, `MIDDAG_ENV` and `APP_ENV`. Boot step 1 hands the value to
 * `Environment::reportHostHint()`.
 *
 * {@see routeEnvironment()} is the other end of the same hint: the route
 * environment the route loader matches `#[Route(env: ...)]` against.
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

    /**
     * The route environment of this request, for `#[Route(env: ...)]`.
     *
     * The framework's `Environment` has already mapped the hint reported at
     * boot step 1 onto its own name, and `RouteEnvironment` maps that onto the
     * three route names (`dev`, `test`, `prod`), anything unknown being `prod`.
     * The adapter keeps no table of its own.
     */
    public static function routeEnvironment(): string
    {
        return RouteEnvironment::fromFrameworkEnvironment(Environment::getEnvironment());
    }
}
