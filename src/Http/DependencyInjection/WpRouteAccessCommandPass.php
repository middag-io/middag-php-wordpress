<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\DependencyInjection;

use Middag\Framework\Http\HttpKernelFactory;
use Middag\WordPress\Http\Routing\WpRouteAccessReport;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Routing\RouteCollection;

/**
 * Points the framework's route access command at the merged
 * collection of {@see WpRouteAccessReport} (WP-008, rule 27): the command
 * takes one collection, and the router's holds no REST route. The library
 * ships no second report. The command exists only with `symfony/console`.
 *
 * @internal
 */
final class WpRouteAccessCommandPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(HttpKernelFactory::ROUTES_ACCESS_COMMAND_ID)) {
            return;
        }

        $container->getDefinition(HttpKernelFactory::ROUTES_ACCESS_COMMAND_ID)->replaceArgument(0, (new Definition(RouteCollection::class))
            ->setFactory([new Reference(WpRouteAccessReport::class), 'routes']));
    }
}
