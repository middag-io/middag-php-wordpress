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

use Middag\WordPress\Security\WpCapabilityMap;

/**
 * Immutable description of the top-level wp-admin menu entry an
 * {@see AdminRouteRegistrar} registers.
 *
 * The menu slug is NOT stored here — it is derived from the host component name
 * by the registrar, so the brand never appears as a literal. `routeBase` is the
 * path this page dispatches to when no explicit `?route` is present, and the
 * base of the routes it owns: a route outside it is not served through this
 * page (WP-008, rule 23).
 *
 * `capabilityKey` is a domain capability key of the product's
 * {@see WpCapabilityMap}, never a WordPress capability: the registrar passes
 * the mapped capability to the menu, and the kernel's access gate decides
 * every request of the page on this key joined with the action's `#[Auth]`
 * (WP-008, rules 10 and 23). There is no default.
 *
 * @api
 */
final readonly class MenuPage
{
    public function __construct(
        public string $pageTitle,
        public string $menuTitle,
        public string $capabilityKey,
        public string $icon = '',
        public ?int $position = null,
        public string $routeBase = '/',
    ) {}
}
