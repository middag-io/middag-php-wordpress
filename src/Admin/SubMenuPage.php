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
 * Immutable description of one wp-admin submenu entry.
 *
 * `slugSuffix` is appended to the component name by the registrar to form the
 * page slug (`{component}-{suffix}`). `routeBase` is the path this submenu
 * dispatches to when no explicit `?route` is present, and the base of the
 * routes it owns: a route outside it is not served through this page (WP-008,
 * rule 23). `capabilityKey` is a domain capability key of the product's
 * {@see WpCapabilityMap}; null means the key of the main {@see MenuPage}
 * (WP-008, rule 10).
 *
 * @api
 */
final readonly class SubMenuPage
{
    public function __construct(
        public string $slugSuffix,
        public string $pageTitle,
        public string $menuTitle,
        public string $routeBase = '/',
        public ?string $capabilityKey = null,
    ) {}
}
