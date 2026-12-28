<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Logging\DependencyInjection;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * Keeps the logger chain of WP-009 rule 5 fixed: the container's
 * `LoggerInterface` is `FailSafeLogger(RedactingLogger(TraceLogger(inner)))`. A
 * plugin that binds its own `LoggerInterface` replaces the inner logger, never
 * the three decorators: its definition moves to the inner id, still redacted and still
 * fail-safe.
 *
 * @internal
 */
final readonly class WpLoggerChainPass implements CompilerPassInterface
{
    public function __construct(
        private Definition $chain,
        private string $innerId,
    ) {}

    public function process(ContainerBuilder $container): void
    {
        if ($container->hasAlias(LoggerInterface::class)) {
            $container->setAlias($this->innerId, (string) $container->getAlias(LoggerInterface::class));
            $container->removeAlias(LoggerInterface::class);
        } elseif ($container->hasDefinition(LoggerInterface::class) && $container->getDefinition(LoggerInterface::class) !== $this->chain) {
            $container->setDefinition($this->innerId, $container->getDefinition(LoggerInterface::class));
        }

        $container->setDefinition(LoggerInterface::class, $this->chain);
    }
}
