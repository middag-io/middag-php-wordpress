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

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * WP-009 rule 14: `kernel.debug` follows `WP_DEBUG` and governs the log level
 * only; whether a response may carry debug detail follows
 * `WpDebug::$displayEnabled`, read in the request. A site with `WP_DEBUG` on
 * and `WP_DEBUG_DISPLAY` off (debug to the log) therefore logs at debug and
 * answers no detail.
 *
 * The framework passes `%kernel.debug%` to three listeners that decide what a
 * response shows: the debug mark that `ApiResponses::errorResponse()` reads,
 * the exception render listener that hands the raw 5xx message to the
 * renderer, and Symfony's router listener (its welcome page). This pass gives
 * each of them the display decision instead, as a runtime factory, so the
 * display of errors is never compiled into the dump.
 *
 * @internal
 */
final readonly class WpDebugDisplayPass implements CompilerPassInterface
{
    /** @var array<string, int> service id => index of its debug argument */
    public const array DISPLAY_ARGUMENTS = [
        'middag.listener.debug_mark' => 0,
        'middag.listener.exception_render' => 1,
        'router_listener' => 5,
    ];

    public function process(ContainerBuilder $container): void
    {
        foreach (self::DISPLAY_ARGUMENTS as $id => $index) {
            if (!$container->hasDefinition($id)) {
                continue;
            }

            $container->getDefinition($id)->replaceArgument($index, self::displayEnabledDefinition());
        }
    }

    /**
     * The display decision of this request, for the factory above.
     */
    public static function displayEnabled(): bool
    {
        return WpDebug::fromConstants()->displayEnabled;
    }

    private static function displayEnabledDefinition(): Definition
    {
        return (new Definition('bool'))->setFactory([self::class, 'displayEnabled']);
    }
}
