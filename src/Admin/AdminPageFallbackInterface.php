<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Admin;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What an admin page renders when its request matches no route.
 *
 * The library registers {@see AdminRouteRegistrar}, so it cannot receive a
 * product closure: the product binds this interface in its kernel's
 * `services()` (`$builder->setAlias(AdminPageFallbackInterface::class,
 * MyFallback::class)`). Without a binding, a request that matches no route
 * answers 404 (405 when the page's route takes other methods).
 *
 * The registrar calls it only for a safe request (GET or HEAD) on a path of
 * its own page (under the page's route base), after the
 * kernel's access gate granted the page's own requirement (WP-008, rule 23).
 * It runs outside the kernel, so it only renders: it changes no state. Its
 * response is emitted like a route's (WP-007, rule 13).
 *
 * @api
 */
interface AdminPageFallbackInterface
{
    /**
     * @param string  $pageSlug the registered page slug of the request
     * @param string  $path     the synthetic route path that matched nothing
     * @param Request $request  the request the entry built, re-targeted at $path
     */
    public function render(string $pageSlug, string $path, Request $request): Response;
}
