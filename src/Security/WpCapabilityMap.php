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
use Middag\WordPress\Security\Enum\WooCommerceCapability;
use Middag\WordPress\Security\Enum\WpCapability;

/**
 * The product's map from domain keys to its own WordPress capabilities.
 *
 * The map is a bijection onto the capabilities the plugin registers and never
 * names a WordPress core or WooCommerce capability. An empty map grants
 * nothing: every key is unmapped, so the checker denies it.
 *
 * @api
 */
final readonly class WpCapabilityMap
{
    private const string NAME_PATTERN = '/^[a-z][a-z0-9_]*$/D';

    /**
     * @param array<string, string> $capabilities domain key => WordPress capability name
     * @param list<string>          $own          the capabilities the plugin registers
     * @param list<string>          $objectScoped domain keys whose declaration scope carries a WordPress object id
     *
     * @throws InvalidArgumentException when the map is not a bijection onto `$own`,
     *                                  names a core or WooCommerce capability, or
     *                                  scopes a key it does not map
     */
    public function __construct(
        private array $capabilities,
        array $own,
        private array $objectScoped = [],
    ) {
        $seen = [];

        foreach ($capabilities as $key => $capability) {
            if (preg_match(self::NAME_PATTERN, $capability) !== 1) {
                throw new InvalidArgumentException(sprintf('The capability of key "%s" must match ^[a-z][a-z0-9_]*$.', $key));
            }

            if (WpCapability::tryFrom($capability) !== null || WooCommerceCapability::tryFrom($capability) !== null) {
                throw new InvalidArgumentException(sprintf('Key "%s" maps to the core capability "%s"; map it to a capability of the plugin.', $key, $capability));
            }

            if (isset($seen[$capability])) {
                throw new InvalidArgumentException(sprintf('Keys "%s" and "%s" map to the same capability "%s".', $seen[$capability], $key, $capability));
            }

            if (!\in_array($capability, $own, true)) {
                throw new InvalidArgumentException(sprintf('The capability "%s" of key "%s" is not one the plugin registers.', $capability, $key));
            }

            $seen[$capability] = $key;
        }

        foreach ($own as $capability) {
            if (!isset($seen[$capability])) {
                throw new InvalidArgumentException(sprintf('The plugin capability "%s" has no key in the map.', $capability));
            }
        }

        foreach ($objectScoped as $key) {
            if (!\array_key_exists($key, $capabilities)) {
                throw new InvalidArgumentException(sprintf('The object-scoped key "%s" is not a key of the map.', $key));
            }
        }
    }

    public function capabilityFor(string $key): ?string
    {
        return $this->capabilities[$key] ?? null;
    }

    public function isObjectScoped(string $key): bool
    {
        return \in_array($key, $this->objectScoped, true);
    }

    /**
     * @return array<string, string>
     */
    public function all(): array
    {
        return $this->capabilities;
    }
}
