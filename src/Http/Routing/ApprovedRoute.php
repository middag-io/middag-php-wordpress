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

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Matcher\RequestMatcherInterface;
use Symfony\Component\Routing\RequestContext;

/**
 * Writes a match an entry approved into the request's attributes with
 * Symfony's own `RouterListener`, fed that match instead of a matcher: the
 * attributes (route, controller, parameters, `_route_params`, a route
 * mapping) are exactly the ones the kernel's listener would set, and the
 * kernel's listener then skips matching (`_controller` is set), so the
 * kernel runs the route the entry decided on and no other.
 *
 * @internal
 */
final class ApprovedRoute
{
    private function __construct() {}

    /**
     * @param array<string, mixed> $parameters a match of a Symfony matcher
     */
    public static function write(Request $request, array $parameters, HttpKernelInterface $kernel, RequestContext $context): void
    {
        $approved = new readonly class($parameters) implements RequestMatcherInterface {
            /**
             * @param array<string, mixed> $parameters
             */
            public function __construct(private array $parameters) {}

            /**
             * @return array<string, mixed>
             */
            public function matchRequest(Request $request): array
            {
                return $this->parameters;
            }
        };

        (new RouterListener($approved, new RequestStack(), $context, debug: false))
            ->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
    }
}
