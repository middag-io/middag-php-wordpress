<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Session\Fixture;

use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

/**
 * A product's page handling, a host entry of its container: the physical
 * request from the factory, re-targeted at the route path, through the
 * product's own HTTP kernel.
 */
final readonly class SessionPageHandler
{
    public function __construct(
        private HttpKernelInterface $kernel,
        private WpRequestFactory $requests,
    ) {}

    public function handle(string $path): Response
    {
        $request = $this->requests->forRoute($this->requests->fromGlobals(WpSurface::Front), $path);
        $response = $this->kernel->handle($request);

        if ($this->kernel instanceof TerminableInterface) {
            $this->kernel->terminate($request, $response);
        }

        return $response;
    }
}
