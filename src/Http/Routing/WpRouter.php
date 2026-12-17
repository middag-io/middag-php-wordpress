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

use InvalidArgumentException;
use LogicException;
use Middag\Framework\Http\Contract\RouteLoaderInterface;
use Middag\Framework\Http\Routing\RouteLoader;
use Middag\WordPress\Http\Contract\RouterInterface;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Runtime\WpEnvironment;
use Psr\Container\ContainerInterface;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Symfony-backed router for the WordPress adapter, the counterpart of the
 * Moodle adapter's `MoodleRouter`.
 *
 * Routes live in a {@see RouteCollection}; discovery is delegated to the
 * framework {@see RouteLoaderInterface}, which reflection-scans controllers
 * for `#[Route]` attributes (class-level attribute = path/name group).
 * Controllers declare their own routes, and the same collection feeds matching
 * and URL generation.
 *
 * The router is a Symfony {@see UrlGeneratorInterface} (and so a
 * `RequestContextAwareInterface`): `generate()` and `generateUrl()` return the
 * same string, never an empty one, and throw Symfony's routing exceptions for
 * an unknown route, a missing mandatory parameter or a parameter outside its
 * requirement. `NETWORK_PATH` is not supported and throws.
 *
 * URL generation returns Symfony PATHS (`/collaborators/42`) by default. The
 * router does not compose wp-admin URLs: the admin surface
 * (`AdminRouteRegistrar`) passes the path in the `route` query argument of its
 * menu page (`admin.php?page={slug}&route={path}`), and the consumer builds
 * that URL. An absolute URL (`ABSOLUTE_URL`) takes its scheme, host and port
 * from the context: the stored `siteurl` until {@see initializeContext()}
 * reads the request, never `is_ssl()` or the client's `Host` header.
 *
 * @api
 */
final class WpRouter implements RouterInterface, UrlGeneratorInterface
{
    private readonly RouteCollection $routes;

    private RequestContext $context;

    private readonly UrlGenerator $generator;

    private readonly RouteLoaderInterface $loader;

    /**
     * Without a loader, the default one carries the route environment of the
     * host, so `#[Route(env: ...)]` is honoured on WordPress as it is on the
     * standalone composition. A null default is the only way to build it: a
     * promoted default cannot call a method.
     */
    public function __construct(
        ?RouteLoaderInterface $loader = null,
        private readonly WpRequestFactory $requests = new WpRequestFactory(),
    ) {
        $this->loader = $loader ?? new RouteLoader(WpEnvironment::routeEnvironment());
        $this->routes = new RouteCollection();
        $this->context = $this->defaultContext();
        $this->generator = new UrlGenerator($this->routes, $this->context);
    }

    public function initializeContext(): void
    {
        $context = (new RequestContext())->fromRequest($this->requests->fromGlobals(WpSurface::Front));

        // Admin dispatch matches synthetic paths carried by the `route` query
        // parameter, not the physical /wp-admin/... URI — keep the base URL
        // empty so generated paths stay host-root-relative.
        $context->setBaseUrl('');

        $this->setContext($context);
    }

    public function getRoutes(): RouteCollection
    {
        return $this->routes;
    }

    public function getContext(): RequestContext
    {
        return $this->context;
    }

    public function setContext(RequestContext $context): void
    {
        $this->context = $context;
        $this->generator->setContext($context);
    }

    public function register(
        string $name,
        string $path,
        string $controller,
        string $method,
        array $requirements = [],
        array $methods = [],
    ): void {
        // An empty list goes to the Route as it is: Symfony treats it as any
        // method, and upper-cases every method it is given.
        $this->routes->add($name, new Route(
            path: $path,
            defaults: ['_controller' => [$controller, $method]],
            requirements: $requirements,
            methods: $methods,
        ));
    }

    public function scanAnnotations(ContainerInterface $container, ?string $specificClass = null): void
    {
        $this->loader->loadRoutes($this->routes, $container, $specificClass);
    }

    public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
    {
        if ($referenceType === self::NETWORK_PATH) {
            throw new InvalidArgumentException('A network-path URL reference is not supported by the WordPress router; use ABSOLUTE_PATH or ABSOLUTE_URL.');
        }

        return $this->generator->generate($name, $parameters, $referenceType);
    }

    public function generateUrl(
        string $route,
        array $parameters = [],
        int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH,
    ): string {
        return $this->generate($route, $parameters, $referenceType);
    }

    /**
     * The context used before a request is known: the scheme, host and port of
     * the stored `siteurl` option, read through the request factory's origin
     * rule (never `is_ssl()`, the `admin_url` or `site_url` filters, or the
     * client's `Host` header). Symfony's defaults when WordPress is not loaded
     * or the option is unusable. The base URL stays empty (see
     * {@see initializeContext()}).
     */
    private function defaultContext(): RequestContext
    {
        $context = new RequestContext();

        if (!function_exists('get_option')) {
            return $context;
        }

        try {
            ['scheme' => $scheme, 'host' => $host, 'port' => $port] = $this->requests->origin(WpSurface::Admin);
        } catch (LogicException) {
            // No usable stored URL yet (for example during installation):
            // keep Symfony's neutral context rather than guess from the request.
            return $context;
        }

        $context->setScheme($scheme);
        $context->setHost($host);

        if ('https' === $scheme) {
            $context->setHttpsPort($port);
        } else {
            $context->setHttpPort($port);
        }

        return $context;
    }
}
