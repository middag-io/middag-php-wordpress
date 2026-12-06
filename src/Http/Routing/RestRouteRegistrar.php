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

use LogicException;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Http\Contract\RestControllerInterface;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Runtime\WpBootstrap;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * REST routing surface for {@see RestControllerInterface} controllers: each
 * controller lists its routes (`routes(): list<RestRoute>`) and the registrar
 * registers every one through {@see WpRestKernel::registerRoute()} under the
 * per-component namespace `{componentName}/{version}` (default `v1`), so two
 * plugins in one request expose disjoint `/wp-json/{slug}/v1/*` roots.
 *
 * Access is the action's `#[Auth]`, read by the gate; the registrar has no
 * access parameter and no controller supplies a permission callback
 * (WP-008, rule 19). The attribute counterpart is
 * {@see RestRouteAttributeRegistrar}; the sibling surfaces are
 * {@see AdminRouteRegistrar} and {@see PublicRouteRegistrar}.
 *
 * @api
 */
final class RestRouteRegistrar
{
    /**
     * @var list<class-string<RestControllerInterface>>
     */
    private array $controllers = [];

    private readonly string $apiNamespace;

    /**
     * @param ServiceLocator<mixed> $restControllers the services tagged `middag.rest_controller`
     */
    public function __construct(
        #[AutowireLocator(WpBootstrap::REST_CONTROLLER_TAG)]
        private readonly ServiceLocator $restControllers,
        private readonly WpRestKernel $kernel,
        HostComponentContextInterface $context,
        string $apiVersion = 'v1',
    ) {
        $this->apiNamespace = $context->componentName() . '/' . $apiVersion;
    }

    /**
     * @param class-string<RestControllerInterface> $controllerClass
     */
    public function addController(string $controllerClass): void
    {
        $this->controllers[] = $controllerClass;
    }

    /**
     * Register every route of every controller (call on `rest_api_init`).
     *
     * @throws LogicException when a controller is not a tagged {@see RestControllerInterface} service, or a route cannot be registered
     */
    public function register(): void
    {
        foreach ($this->buildRoutes() as $spec) {
            $this->kernel->registerRoute($this->apiNamespace, $spec['path'], $spec['methods'], $spec['controller'], $spec['action']);
        }
    }

    /**
     * Every route every controller lists, as WordPress route specs: the
     * routes {@see register()} registers and the access report reads.
     *
     * @internal read by {@see register()} and {@see WpRouteAccessReport} only
     *
     * @return list<array{path: string, methods: list<string>, controller: class-string<RestControllerInterface>, action: string}>
     *
     * @throws LogicException when a controller is not a tagged {@see RestControllerInterface} service
     */
    public function buildRoutes(): array
    {
        $specs = [];

        foreach ($this->controllers as $controllerClass) {
            $controller = $this->controller($controllerClass);

            if (!$controller instanceof RestControllerInterface || $controller::class !== $controllerClass) {
                throw new LogicException(sprintf('The REST controller "%s" must be a service of that class, tagged "%s", that implements %s.', $controllerClass, WpBootstrap::REST_CONTROLLER_TAG, RestControllerInterface::class));
            }

            foreach ($controller->routes() as $route) {
                $specs[] = ['path' => $route->path, 'methods' => [$route->method], 'controller' => $controllerClass, 'action' => $route->action];
            }
        }

        return $specs;
    }

    public function getNamespace(): string
    {
        return $this->apiNamespace;
    }

    /**
     * The tagged controller service of a class, or null when the locator does not hold it.
     */
    private function controller(string $controllerClass): ?object
    {
        try {
            $controller = $this->restControllers->get($controllerClass);
        } catch (ServiceNotFoundException) {
            return null;
        }

        return \is_object($controller) ? $controller : null;
    }
}
