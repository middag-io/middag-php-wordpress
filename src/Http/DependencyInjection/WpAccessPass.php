<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\DependencyInjection;

use LogicException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\AccessSource;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Kernel\StartErrors;
use Middag\WordPress\Http\Contract\RestControllerInterface;
use Middag\WordPress\Runtime\WpBootstrap;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Fails the compile when a REST route requires login and declares no
 * capability (WP-008, rule 4).
 *
 * On WordPress any visitor can be a logged-in user (a subscriber on a site
 * that lets visitors register, a shop customer), so login is never an
 * authorization: every route that is not public by `#[Auth(login: false)]`
 * declares at least one capability. The pass reads, with the framework's
 * requirement reader, every action of every service tagged
 * `middag.rest_controller`: the `#[Route]` actions, and for a
 * {@see RestControllerInterface} every public method but `routes()`, since
 * its route list is known only at run time. A static method is read like any
 * other: a route may name it, and `WpRestKernel::registerRoute()` refuses it
 * at run time. It throws a `LogicException`
 * that names the route, the controller and the action.
 *
 * The pass reads the user-callback actions too (rule 25): every method that
 * carries `#[Auth]` on a class tagged `middag.host_entry`, which a callback
 * names to `WpCallbackGate`. A class without `#[Auth]` on the class or a
 * method, such as a system callback's service, is not read. A front route
 * is added at run time and is refused by `PublicRouteRegistrar::addRoute()`.
 *
 * An admin route is joined with its page's capability by the admin entry, so
 * it is never login-only at run time and is not read here.
 *
 * @internal
 */
final class WpAccessPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $reader = new AccessRequirementReader();
        $errors = StartErrors::of($container);

        foreach (array_keys($container->findTaggedServiceIds(WpBootstrap::REST_CONTROLLER_TAG)) as $id) {
            $definition = $container->findDefinition($id);
            $class = $container->getParameterBag()->resolveValue($definition->getClass() ?? $id);

            if ($definition->isAbstract() || !\is_string($class) || !class_exists($class)) {
                continue;
            }

            foreach ($this->actionsOf(new ReflectionClass($class)) as $action => $route) {
                $requirements = $reader->forAction($class, $action);

                if ($requirements->source !== AccessSource::OptOut && $requirements->requirements === []) {
                    $errors->add(new LogicException(sprintf(
                        'The REST route %s, action %s::%s(), requires login and declares no capability; on WordPress any visitor can be a logged-in user. Declare #[Auth(capabilities: [...])] with a key of the capability map, or #[Auth(login: false)] for a public route.',
                        $route,
                        $class,
                        $action,
                    )));
                }
            }
        }

        // The user-callback actions (rule 25): a method that carries #[Auth]
        // on a class read by id. A class without #[Auth] (a system callback
        // such as a task service) is not read; a #[Route] action is a route
        // of a surface, decided there.
        foreach (array_keys($container->findTaggedServiceIds(HostVisibilityPass::HOST_ENTRY_TAG)) as $id) {
            $definition = $container->findDefinition($id);
            $class = $container->getParameterBag()->resolveValue($definition->getClass() ?? $id);

            if ($definition->isAbstract() || !\is_string($class) || !class_exists($class)) {
                continue;
            }

            foreach ($this->callbackActionsOf(new ReflectionClass($class)) as $action) {
                $requirements = $reader->forAction($class, $action);

                if ($requirements->source !== AccessSource::OptOut && $requirements->requirements === []) {
                    $errors->add(new LogicException(sprintf(
                        'The callback action %s::%s() requires login and declares no capability; on WordPress any visitor can be a logged-in user. Declare #[Auth(capabilities: [...])] with a key of the capability map, or #[Auth(login: false)].',
                        $class,
                        $action,
                    )));
                }
            }
        }

        $errors->settle();
    }

    /**
     * The user-callback actions of a class read by id: every public instance
     * method that carries `#[Auth]`, and every one the class declares when
     * `#[Auth]` is on the class; never a `#[Route]` action.
     *
     * @param ReflectionClass<object> $class
     *
     * @return list<string>
     */
    private function callbackActionsOf(ReflectionClass $class): array
    {
        $onClass = $class->getAttributes(Auth::class) !== [];
        $actions = [];

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $name = $method->getName();

            if ($method->isStatic() || $method->isConstructor() || ($name !== '__invoke' && str_starts_with($name, '__')) || $method->getAttributes(Route::class) !== []) {
                continue;
            }

            if ($method->getAttributes(Auth::class) !== [] || ($onClass && $method->getDeclaringClass()->getName() === $class->getName())) {
                $actions[] = $name;
            }
        }

        return $actions;
    }

    /**
     * The actions of a REST controller, each with the route that names it.
     *
     * @param ReflectionClass<object> $class
     *
     * @return array<string, string> action => route
     */
    private function actionsOf(ReflectionClass $class): array
    {
        $actions = [];
        $classRoutes = $class->getAttributes(Route::class);
        $listed = $class->implementsInterface(RestControllerInterface::class);

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $name = $method->getName();

            if ($method->isConstructor() || ($name !== '__invoke' && str_starts_with($name, '__'))) {
                continue;
            }

            $routes = $method->getAttributes(Route::class);

            // routes() of a listed controller is its route list, not an
            // action; on any other controller, or with a #[Route], it is read.
            if ($listed && $name === 'routes' && $routes === []) {
                continue;
            }

            if ($routes === [] && $name === '__invoke') {
                $routes = $classRoutes;
            }

            if ($routes !== []) {
                $paths = array_map(static function ($route): string {
                    $path = $route->newInstance()->path;

                    return \is_string($path) ? $path : (string) json_encode($path);
                }, $routes);
                $actions[$name] = '"' . implode('", "', $paths) . '"';
            } elseif ($listed) {
                $actions[$name] = sprintf('listed by %s::routes()', $class->getName());
            }
        }

        return $actions;
    }
}
