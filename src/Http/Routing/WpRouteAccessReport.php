<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Routing;

use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\RouteAccessReport;
use Middag\Framework\Http\Security\RouteAccessRow;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The access every route of a product answers, on its three surfaces
 * (WP-008, rule 27), read with the same requirement reader as the gate.
 *
 * {@see routes()} merges the admin and front routes of the router and the
 * REST routes of both registrars into one collection, with the names
 * prefixed `admin:`, `front:` and `rest:` (a REST route's path is its
 * namespace and its WordPress path, its methods empty for every method);
 * {@see rows()} is the framework's `RouteAccessReport` over it, with the
 * CSRF step on. The framework's route access console command
 * reads the same collection, so `--changed` lists every route that
 * requires login only because an authenticator is bound and `--strict`
 * fails for any of them and prints each route exempt from CSRF.
 *
 * The report reads the routes registered when it runs: a product calls it
 * after it added its admin, front and REST routes.
 *
 * @api
 */
final readonly class WpRouteAccessReport
{
    public function __construct(
        private WpRouter $router,
        private RestRouteRegistrar $imperative,
        private RestRouteAttributeRegistrar $attribute,
        private AccessRequirementReader $reader,
    ) {}

    /**
     * @return list<RouteAccessRow>
     */
    public function rows(): array
    {
        return RouteAccessReport::fromRoutes($this->routes(), $this->reader, true, true);
    }

    /**
     * The merged collection of the three surfaces.
     */
    public function routes(): RouteCollection
    {
        $routes = new RouteCollection();

        foreach ($this->router->getRoutes()->all() as $name => $route) {
            $surface = $route->getOption(PublicRouteRegistrar::FRONT_OPTION) === true ? 'front' : 'admin';
            $routes->add($surface . ':' . $name, clone $route);
        }

        foreach ([[$this->imperative->getNamespace(), $this->imperative->buildRoutes()], [$this->attribute->getNamespace(), $this->attribute->buildRoutes()]] as [$namespace, $specs]) {
            foreach ($specs as $spec) {
                $path = '/' . trim($namespace, '/') . $spec['path'];
                $routes->add(
                    sprintf('rest:%s %s %s::%s', implode('|', $spec['methods']) ?: 'ANY', $path, $spec['controller'], $spec['action']),
                    new Route($path, ['_controller' => [$spec['controller'], $spec['action']]], methods: $spec['methods']),
                );
            }
        }

        return $routes;
    }
}
