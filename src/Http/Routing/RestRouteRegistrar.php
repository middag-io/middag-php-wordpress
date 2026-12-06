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
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Http\Contract\RestControllerInterface;
use Middag\WordPress\Http\ControllerDeclarations;
use Middag\WordPress\Runtime\WpBootstrap;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * REST routing surface: collects {@see RestControllerInterface} controllers and
 * hands each the per-component namespace on register().
 *
 * The namespace is derived from the host component — `{componentName}/{version}`
 * (default version `v1`) — instead of a hardcoded brand literal, so two plugins
 * in the same request expose disjoint `/wp-json/{slug}/v1/*` roots. The optional
 * version keeps the escape hatch the old free-form namespace param offered.
 *
 * Authorization here is the controller's own: the permission callbacks it
 * passes to `register_rest_route()`. This surface does not read `#[Auth]`, so
 * a controller that declares it anywhere (the class, a method, an ancestor, a
 * trait or an interface) is refused with a {@see LogicException} instead of
 * running without the declared protection. Routes that need `#[Auth]` are
 * declared with `#[Route]` and registered with {@see RestRouteAttributeRegistrar}.
 *
 * Sibling surfaces: {@see AdminRouteRegistrar} (wp-admin
 * menus) and {@see PublicRouteRegistrar} (front-end rewrite).
 *
 * @api
 */
final class RestRouteRegistrar
{
    /**
     * @var array<class-string<RestControllerInterface>>
     */
    private array $controllers = [];

    private readonly string $apiNamespace;

    /**
     * @param ServiceLocator<mixed> $restControllers the services tagged `middag.rest_controller`
     */
    public function __construct(
        #[AutowireLocator(WpBootstrap::REST_CONTROLLER_TAG)]
        private readonly ServiceLocator $restControllers,
        HostComponentContextInterface $context,
        string $apiVersion = 'v1',
    ) {
        $this->apiNamespace = $context->componentName() . '/' . $apiVersion;
    }

    public function addController(string $controllerClass): void
    {
        $this->controllers[] = $controllerClass;
    }

    /**
     * @throws LogicException when a controller declares #[Auth]
     */
    public function register(): void
    {
        foreach ($this->controllers as $controllerClass) {
            $controller = $this->restControllers->get($controllerClass);

            if ($controller instanceof RestControllerInterface) {
                $this->refuseAuth($controller);
                $controller->registerRoutes($this->apiNamespace);
            }
        }
    }

    public function getNamespace(): string
    {
        return $this->apiNamespace;
    }

    /**
     * @throws LogicException when the controller declares #[Auth]
     */
    private function refuseAuth(RestControllerInterface $controller): void
    {
        if (ControllerDeclarations::declaresAnywhere($controller::class, Auth::class)) {
            throw new LogicException(sprintf(
                '%s declares #[Auth], but %s does not read it: its routes are authorized only by the permission callbacks the controller passes. Declare the routes with #[Route] and register the controller with %s, or remove #[Auth].',
                $controller::class,
                self::class,
                RestRouteAttributeRegistrar::class,
            ));
        }
    }
}
