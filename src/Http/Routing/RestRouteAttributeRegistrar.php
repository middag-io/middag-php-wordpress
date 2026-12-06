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
use Middag\Framework\Http\Contract\RouteLoaderInterface;
use Middag\Framework\Http\Routing\RouteLoader;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Runtime\WpBootstrap;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Attribute REST routing surface: the declarative counterpart of
 * {@see RestRouteRegistrar}. Controllers declare their routes with Symfony
 * `#[Route]` attributes; the registrar reads them through the framework
 * {@see RouteLoaderInterface}, translates each path to a WordPress pattern and
 * registers it through {@see WpRestKernel::registerRoute()}, the same path the
 * imperative registrar takes (WP-008, rule 19).
 *
 * A `#[Route]` without `methods` takes every method
 * (`WP_REST_Server::ALLMETHODS`). WordPress matches the route itself, so the
 * fields it cannot honour (`host`, `schemes`, `condition`, `options`,
 * `locale`, `format`, `stateless`, `alias`) make the registration throw,
 * naming the action and the field, instead of being dropped.
 *
 * A controller is a service tagged `middag.rest_controller`, the tag the
 * access compile check reads.
 *
 * @api
 */
final class RestRouteAttributeRegistrar
{
    /** The `#[Route]` fields a WordPress REST route cannot honour. */
    public const array UNSUPPORTED_FIELDS = ['host', 'schemes', 'condition', 'options', 'locale', 'format', 'stateless', 'alias'];

    /**
     * @var list<class-string>
     */
    private array $controllers = [];

    private readonly string $apiNamespace;

    /**
     * @param ServiceLocator<mixed> $restControllers the services tagged `middag.rest_controller`
     */
    public function __construct(
        private readonly WpRestKernel $kernel,
        HostComponentContextInterface $context,
        #[AutowireLocator(WpBootstrap::REST_CONTROLLER_TAG)]
        private readonly ServiceLocator $restControllers,
        private readonly RouteLoaderInterface $loader = new RouteLoader(),
        string $apiVersion = 'v1',
    ) {
        $this->apiNamespace = $context->componentName() . '/' . $apiVersion;
    }

    /**
     * @param class-string $controllerClass
     */
    public function addController(string $controllerClass): void
    {
        $this->controllers[] = $controllerClass;
    }

    public function getNamespace(): string
    {
        return $this->apiNamespace;
    }

    /**
     * Every registered controller's `#[Route]` attributes as WordPress route
     * specs; an empty `methods` list means every method.
     *
     * @return list<array{path: string, methods: list<string>, controller: class-string, action: string}>
     *
     * @throws LogicException when a controller is not a tagged service, or a route declares a field WordPress cannot honour
     */
    public function buildRoutes(): array
    {
        $specs = [];

        foreach ($this->controllers as $controllerClass) {
            if ($this->controller($controllerClass) === null) {
                throw new LogicException(sprintf('The REST controller "%s" must be a service tagged "%s".', $controllerClass, WpBootstrap::REST_CONTROLLER_TAG));
            }

            $this->refuseUnsupportedFields($controllerClass);

            $collection = new RouteCollection();
            $this->loader->loadRoutes($collection, $this->restControllers, $controllerClass);

            foreach ($collection as $route) {
                /** @var array{0: class-string, 1: string} $controllerRef */
                $controllerRef = $route->getDefault('_controller');
                [$class, $action] = $controllerRef;

                $specs[] = [
                    'path' => RestPathTranslator::toWordPress($route->getPath(), $route->getRequirements(), $route->getDefaults()),
                    'methods' => array_values($route->getMethods()),
                    'controller' => $class,
                    'action' => $action,
                ];
            }
        }

        return $specs;
    }

    /**
     * Register every route with WordPress (call on `rest_api_init`). Every
     * route is read before the first one is registered.
     */
    public function register(): void
    {
        foreach ($this->buildRoutes() as $spec) {
            $this->kernel->registerRoute($this->apiNamespace, $spec['path'], $spec['methods'], $spec['controller'], $spec['action']);
        }
    }

    /**
     * @param class-string $controllerClass
     *
     * @throws LogicException naming `Class::method` and the first field WordPress cannot honour
     */
    private function refuseUnsupportedFields(string $controllerClass): void
    {
        $class = new ReflectionClass($controllerClass);
        $classRoutes = $class->getAttributes(Route::class);

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $methodRoutes = $method->getAttributes(Route::class);

            if ($methodRoutes === [] && ($method->getName() !== '__invoke' || $classRoutes === [])) {
                continue;
            }

            foreach ([...$classRoutes, ...$methodRoutes] as $attribute) {
                $field = $this->unsupportedField($attribute->newInstance());

                if ($field !== null) {
                    throw new LogicException(sprintf(
                        'The REST route of %s::%s() declares #[Route(%s: ...)], which a WordPress REST route cannot honour; remove it.',
                        $controllerClass,
                        $method->getName(),
                        $field,
                    ));
                }
            }
        }
    }

    private function unsupportedField(Route $route): ?string
    {
        $defaults = $route->defaults;
        $declared = [
            'host' => ($route->host ?? '') !== '',
            'schemes' => $route->schemes !== [],
            'condition' => ($route->condition ?? '') !== '',
            'options' => $route->options !== [],
            'locale' => \array_key_exists('_locale', $defaults),
            'format' => \array_key_exists('_format', $defaults),
            'stateless' => \array_key_exists('_stateless', $defaults),
            'alias' => $route->aliases !== [],
        ];

        foreach (self::UNSUPPORTED_FIELDS as $field) {
            if ($declared[$field]) {
                return $field;
            }
        }

        return null;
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
