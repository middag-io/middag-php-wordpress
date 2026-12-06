<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http;

use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Contract\CapabilityDefinitionInterface;

/**
 * Resolves what a WordPress capability check needs from a rich #[Auth]
 * requirement: its definition, its capability key and the meta-capability
 * object id. Shared by the page-controller base and the REST kernel so both
 * read a requirement the same way.
 *
 * WordPress has no context model: only the object id is resolved, and the
 * `contextlevel` of a source is not read.
 *
 * @internal
 */
final class RequirementResolver
{
    private const string INSTANCE = 'instanceid';

    /**
     * The requirement's definition object, else the service of its definition
     * class in the locator of capability definitions (the services tagged
     * `middag.capability_definition`). A definition the locator does not hold
     * is unknown: null, which the caller denies. Nothing builds a definition
     * class with `new`.
     */
    public static function definitionOf(CapabilityRequirement $requirement, ?CapabilityDefinitionLocator $definitions): ?CapabilityDefinitionInterface
    {
        if ($requirement->definition instanceof CapabilityDefinitionInterface) {
            return $requirement->definition;
        }

        $class = $requirement->definitionClass;

        if ($class === null || !$definitions instanceof CapabilityDefinitionLocator) {
            return null;
        }

        return $definitions->find($class);
    }

    /**
     * The capability key: the requirement's reference, else its definition's.
     * Null when neither yields a non-empty key.
     */
    public static function capabilityOf(CapabilityRequirement $requirement, ?CapabilityDefinitionInterface $definition): ?string
    {
        $capability = $requirement->key() ?? $definition?->capabilityReference()->key;

        return $capability !== null && $capability !== '' ? $capability : null;
    }

    /**
     * The meta-capability object id, from the highest source that sets one:
     * the requirement's `instanceid` option, then its definition's, then
     * `$fallback` (the instance id of the declaration that brought it). Zero
     * means "no object": a global check.
     *
     * Null is a refusal, which the caller denies: an `instanceid` option that
     * is not a non-negative integer (an integer string counts; null, a
     * negative, a float or any other value does not), or a negative
     * fallback. An explicit but invalid object id never degrades to a check
     * without one, nor to a lower source.
     */
    public static function objectIdOf(CapabilityRequirement $requirement, ?CapabilityDefinitionInterface $definition, int $fallback): ?int
    {
        foreach ([$requirement->options, $definition?->capabilityOptions() ?? []] as $source) {
            if (array_key_exists(self::INSTANCE, $source)) {
                return self::nonNegativeId($source[self::INSTANCE]);
            }
        }

        return $fallback >= 0 ? $fallback : null;
    }

    private static function nonNegativeId(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return is_int($id) ? $id : null;
    }
}
