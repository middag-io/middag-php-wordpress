<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Host;

use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use ReflectionClass;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The routes of a set as pages of the site, by the front entry of the library:
 * `/proof-page/<method>/<path>`, because there an address has one action.
 */
final class Pages
{
    /** @param list<class-string> $controllers */
    public static function register(CaseKernel $kernel, array $controllers): void
    {
        $kernel->hook('init', static function () use ($controllers): void {
            $pages = CaseKernel::get(PublicRouteRegistrar::class);

            foreach ($controllers as $controller) {
                foreach ((new ReflectionClass($controller))->getMethods() as $method) {
                    foreach ($method->getAttributes(Route::class) as $attribute) {
                        $route = $attribute->newInstance();
                        $name = strtolower($method->class . '.' . $method->name);
                        $pages->addRoute(str_replace('\\', '.', $name), '/proof-page/' . strtolower($route->methods[0]) . $route->path, $controller, $method->name, ['id' => '\w+'], $route->methods);
                    }
                }
            }

            $pages->register();
        });
        $kernel->hook('template_redirect', CaseKernel::handle(...), 1);
    }
}
