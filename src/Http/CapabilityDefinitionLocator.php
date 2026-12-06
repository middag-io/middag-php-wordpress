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

use Middag\Framework\Http\Contract\CapabilityDefinitionInterface;
use Middag\WordPress\Runtime\WpBootstrap;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * The capability definitions of the product, read by class.
 *
 * A locator over the services tagged `middag.capability_definition`, which
 * `WpBootstrap` autoconfigures on every {@see CapabilityDefinitionInterface}
 * service. A definition class the locator does not hold is unknown, and the
 * requirement that names it is denied: nothing builds it with `new`.
 *
 * @internal
 */
final readonly class CapabilityDefinitionLocator
{
    /**
     * @param ServiceLocator<mixed> $definitions
     */
    public function __construct(
        #[AutowireLocator(WpBootstrap::CAPABILITY_DEFINITION_TAG)]
        private ServiceLocator $definitions,
    ) {}

    /**
     * The definition service of the class, or null when the locator does not hold it.
     */
    public function find(string $class): ?CapabilityDefinitionInterface
    {
        if (!\array_key_exists($class, $this->definitions->getProvidedServices())) {
            return null;
        }

        $definition = $this->definitions->get($class);

        return $definition instanceof CapabilityDefinitionInterface ? $definition : null;
    }
}
