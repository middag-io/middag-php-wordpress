<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Security;

use InvalidArgumentException;
use Middag\WordPress\Security\Enum\CapabilityEnumInterface;
use Middag\WordPress\Security\Enum\NormalizesCapability;
use Middag\WordPress\Support\CapabilitySupport;

/**
 * Declarative custom-capability registration: describe which capabilities each
 * role receives once, then apply on plugin activation and remove on
 * deactivation/uninstall. Replaces the ad-hoc `add_cap()` loops every plugin
 * reinvents.
 *
 * ```php
 * $registrar = new CapabilityRegistrar([
 *     'administrator' => ['acme_manage_quotes', 'acme_view_reports'],
 *     'shop_manager'  => ['acme_manage_quotes'],
 * ]);
 * $registrar->register();   // activation
 * $registrar->unregister(); // deactivation
 *
 * // The plugin's map takes what the registrar declares as its own capabilities.
 * $map = new WpCapabilityMap(['quotes.manage' => 'acme_manage_quotes', 'reports.view' => 'acme_view_reports'], $registrar->declared());
 * ```
 *
 * @api
 */
final readonly class CapabilityRegistrar
{
    use NormalizesCapability;

    private const string NAME_PATTERN = '/^[a-z][a-z0-9_]*$/D';

    /**
     * @param array<string, list<CapabilityEnumInterface|string>> $capabilitiesByRole role slug =>
     *                                                                                capabilities to grant (raw
     *                                                                                strings or typed capabilities)
     */
    public function __construct(
        private array $capabilitiesByRole,
    ) {}

    /**
     * The distinct normalized capability names this registrar grants, in the
     * order they are first declared: the `$own` of the plugin's
     * {@see WpCapabilityMap}, so the map and the registrar cannot drift
     * (WP-008, rule 8).
     *
     * @return list<string>
     */
    public function declared(): array
    {
        $names = [];

        foreach ($this->capabilitiesByRole as $capabilities) {
            foreach ($capabilities as $capability) {
                $names[self::capabilityString($capability)] = true;
            }
        }

        return array_keys($names);
    }

    /**
     * Grant every declared capability. Missing roles are skipped (reported in
     * the result map) so a plugin can declare caps for optional roles such as
     * WooCommerce's `shop_manager`.
     *
     * @return array<string, bool> "role:capability" => granted
     *
     * @throws InvalidArgumentException when a capability name does not match `^[a-z][a-z0-9_]*$`
     */
    public function register(): array
    {
        // Check every name before the first grant, so a bad name grants nothing.
        foreach ($this->capabilitiesByRole as $capabilities) {
            foreach ($capabilities as $capability) {
                $name = self::capabilityString($capability);

                if (preg_match(self::NAME_PATTERN, $name) !== 1) {
                    throw new InvalidArgumentException(sprintf('Capability name "%s" must match ^[a-z][a-z0-9_]*$.', $name));
                }
            }
        }

        return $this->apply(granting: true);
    }

    /**
     * Revoke every declared capability.
     *
     * @return array<string, bool> "role:capability" => revoked
     */
    public function unregister(): array
    {
        return $this->apply(granting: false);
    }

    /**
     * @return array<string, bool>
     */
    private function apply(bool $granting): array
    {
        $results = [];

        foreach ($this->capabilitiesByRole as $role => $capabilities) {
            foreach ($capabilities as $capability) {
                $name = self::capabilityString($capability);
                $results[$role . ':' . $name] = $granting
                    ? CapabilitySupport::addCap($role, $name)
                    : CapabilitySupport::removeCap($role, $name);
            }
        }

        return $results;
    }
}
