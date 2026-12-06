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

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Tags one service at compile time, for a service the framework registers
 * after the product's host entries.
 *
 * @internal
 */
final readonly class TagServicePass implements CompilerPassInterface
{
    public function __construct(
        private string $id,
        private string $tag,
    ) {}

    public function process(ContainerBuilder $container): void
    {
        if ($container->hasDefinition($this->id)) {
            $container->getDefinition($this->id)->addTag($this->tag);
        }
    }
}
