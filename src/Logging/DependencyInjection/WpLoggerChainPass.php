<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Logging\DependencyInjection;

use InvalidArgumentException;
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
 * A logger that `set()` would give after the start is refused here: the boot
 * writes to the log before a plugin can call it.
 *
 * @internal
 */
final readonly class WpLoggerChainPass implements CompilerPassInterface
{
    public function __construct(
        private Definition $chain,
        private string $innerId,
    ) {}

    /**
     * @throws InvalidArgumentException when the logger is synthetic, or an alias of one that is
     */
    public function process(ContainerBuilder $container): void
    {
        if ($container->hasAlias(LoggerInterface::class)) {
            $container->setAlias($this->innerId, (string) $container->getAlias(LoggerInterface::class));
            $container->removeAlias(LoggerInterface::class);
        } elseif ($container->hasDefinition(LoggerInterface::class) && $container->getDefinition(LoggerInterface::class) !== $this->chain) {
            $container->setDefinition($this->innerId, $container->getDefinition(LoggerInterface::class));
        }

        $id = $this->innerId;

        while ($container->hasAlias($id)) {
            $id = (string) $container->getAlias($id);
        }

        if ($container->hasDefinition($id) && $container->getDefinition($id)->isSynthetic()) {
            throw new InvalidArgumentException('The logger of the plugin is synthetic, so set() gives it only after the start, and the start already writes to the log. Register LoggerInterface with a class or with a factory. The factory may return an object that already exists.');
        }

        $container->setDefinition(LoggerInterface::class, $this->chain);
    }
}
