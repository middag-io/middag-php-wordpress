<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Contract;

use Psr\Container\ContainerInterface;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Exception\MissingMandatoryParametersException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

/**
 * Adapter-local routing contract, the WordPress counterpart of the Moodle
 * adapter's `RouterInterface`.
 *
 * Wraps a Symfony {@see RouteCollection} and delegates attribute discovery to
 * the framework's `RouteLoaderInterface` (`#[Route]` reflection scan) so
 * controllers declare their own routes instead of a central array.
 *
 * @api
 */
interface RouterInterface
{
    /**
     * Replace the routing context (base URL, host, scheme) with one built from
     * the current request.
     */
    public function initializeContext(): void;

    /**
     * Retrieve the registered route collection.
     */
    public function getRoutes(): RouteCollection;

    /**
     * Get the current routing context (host, scheme, base path). Never null:
     * the router builds one at construction.
     */
    public function getContext(): RequestContext;

    /**
     * Manually register a route.
     *
     * @param array<string, string> $requirements regex requirements for parameters
     * @param list<string>          $methods      allowed HTTP methods; an empty list means any method
     */
    public function register(
        string $name,
        string $path,
        string $controller,
        string $method,
        array $requirements = [],
        array $methods = [],
    ): void;

    /**
     * Scan a controller class for `#[Route]` attributes and register the
     * discovered routes (delegated to the framework route loader).
     */
    public function scanAnnotations(ContainerInterface $container, ?string $specificClass = null): void;

    /**
     * Generate a URL for a named route. Returns the same string as
     * `UrlGeneratorInterface::generate()` and never an empty string.
     *
     * @param array<string, mixed> $parameters
     *
     * @throws RouteNotFoundException              unknown route name
     * @throws MissingMandatoryParametersException a mandatory parameter is missing
     * @throws InvalidParameterException           a parameter does not match its requirement
     */
    public function generateUrl(
        string $route,
        array $parameters = [],
        int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH,
    ): string;
}
