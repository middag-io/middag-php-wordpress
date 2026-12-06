<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture;

use Closure;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A product compiler pass that runs one closure on the container.
 *
 * @internal
 */
final readonly class CallbackPass implements CompilerPassInterface
{
    /**
     * @param Closure(ContainerBuilder): void $callback
     */
    public function __construct(
        private Closure $callback,
    ) {}

    public function process(ContainerBuilder $container): void
    {
        ($this->callback)($container);
    }
}
