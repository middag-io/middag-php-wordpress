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

use Closure;
use Middag\WordPress\Diagnostics\Contract\DiagnosticCheckInterface;
use Middag\WordPress\Diagnostics\Enum\CheckScope;
use Middag\WordPress\Support\OptionSupport;

/**
 * WP-008, plain permalinks: with an empty `permalink_structure` WordPress
 * matches no rewrite rule, so no front route of the plugin is served and the
 * request answers WordPress's own 404. The boot report and `doctor` warn when
 * the plugin has front routes; a plugin with none passes.
 *
 * @internal
 */
final readonly class PermalinkStructureCheck implements DiagnosticCheckInterface
{
    public const string NAME = 'permalink-structure';

    /**
     * @param Closure(): int $frontRoutes the number of front routes the plugin registered
     */
    public function __construct(private Closure $frontRoutes) {}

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
        $routes = ($this->frontRoutes)();

        if ($routes === 0) {
            return CheckResult::pass(self::NAME, 'The plugin has no front route; the permalink structure does not matter to it.');
        }

        if (OptionSupport::get('permalink_structure', '') === '') {
            return CheckResult::warn(self::NAME, sprintf('Plain permalinks: WordPress matches no rewrite rule, so the %d front route(s) of the plugin answer 404. Choose a permalink structure in Settings > Permalinks.', $routes));
        }

        return CheckResult::pass(self::NAME, sprintf('Pretty permalinks: the %d front route(s) of the plugin are served.', $routes));
    }
}
