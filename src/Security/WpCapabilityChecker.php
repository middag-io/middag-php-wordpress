<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Security;

use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Auth\RequirementScope;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Contract\DeclaresCapabilitiesInterface;
use Middag\WordPress\Http\CapabilityDefinitionLocator;
use Middag\WordPress\Http\RequirementResolver;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The framework's capability port on WordPress (WP-008, rule 9).
 *
 * It maps the domain key of a requirement through the plugin's
 * {@see WpCapabilityMap} and asks `current_user_can()` for the current user.
 * It denies whatever it cannot evaluate and never throws:
 *
 * - a key that is not in the map, logged as a warning that names the key;
 * - a scope other than system/0 on a key that is not object-scoped;
 * - on an object-scoped key, an object id (requirement option, definition
 *   option, declaration scope: the order of WP-005) that is not a
 *   non-negative integer; 0 is a global check;
 * - `current_user_can()` or the definition throwing (logged, then denied).
 *
 * @api
 */
final readonly class WpCapabilityChecker implements CapabilityCheckerInterface, DeclaresCapabilitiesInterface
{
    public function __construct(
        private WpCapabilityMap $map,
        private LoggerInterface $logger,
        private ?CapabilityDefinitionLocator $definitions = null,
    ) {}

    /**
     * Whether the plugin's map has the key. A key outside the map is denied to
     * everybody, whatever another plugin registers, so the answer is certain.
     */
    public function declares(string $capability): bool
    {
        return $this->map->capabilityFor($capability) !== null;
    }

    public function isGranted(CapabilityRequirement $requirement): bool
    {
        try {
            $definition = RequirementResolver::definitionOf($requirement, $this->definitions);
            $key = RequirementResolver::capabilityOf($requirement, $definition);
            $capability = $key !== null ? $this->map->capabilityFor($key) : null;

            if ($key === null) {
                return false;
            }

            if ($capability === null) {
                // A key no entry of the map names: denied, and logged so a
                // typo in an #[Auth] is found, not only felt as a 403.
                $this->logger->warning("The capability key {key} is not in the plugin's capability map; access is denied.", ['key' => $key]);

                return false;
            }

            if (!$this->map->isObjectScoped($key)) {
                $scope = $requirement->scope($definition);

                if (!$scope instanceof RequirementScope || $scope->context !== 'system' || $scope->instanceId !== 0) {
                    return false;
                }

                return current_user_can($capability);
            }

            $objectId = RequirementResolver::objectIdOf($requirement, $definition, $requirement->declarationScope()->instanceId ?? 0);

            if ($objectId === null) {
                return false;
            }

            return $objectId > 0 ? current_user_can($capability, $objectId) : current_user_can($capability);
        } catch (Throwable $throwable) {
            $this->logger->error('The capability check failed and is denied: {exception}: {message}', [
                'exception' => $throwable::class,
                'message' => $throwable->getMessage(),
            ]);

            return false;
        }
    }
}
