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

use Middag\WordPress\Http\Routing\RestRoute;
use Middag\WordPress\Http\Routing\RestRouteRegistrar;
use Middag\WordPress\Http\WpRestKernel;

/**
 * A REST controller that lists its routes. {@see RestRouteRegistrar} reads
 * them and registers each through {@see WpRestKernel::registerRoute()}; the
 * controller never calls `register_rest_route()` and supplies no permission
 * callback. Access is the action's `#[Auth]` (WP-008, rule 19).
 *
 * @api
 */
interface RestControllerInterface
{
    /**
     * @return list<RestRoute>
     */
    public function routes(): array;
}
