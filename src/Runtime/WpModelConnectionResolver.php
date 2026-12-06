<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Runtime;

use Closure;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Persistence\Contract\ConnectionResolverInterface;

/**
 * The connection of a product's Model slot (WP-011, "Inertia, the Model slot
 * and the session bags"). The boot sets it before any model runs and the
 * container builds the connection on the first model query, so a boot that
 * never touches a model never touches `$wpdb`.
 *
 * @internal
 */
final class WpModelConnectionResolver implements ConnectionResolverInterface
{
    private ?ConnectionAdapterInterface $connection = null;

    /**
     * @param Closure(): ConnectionAdapterInterface $factory reads the connection from the product's container
     */
    public function __construct(
        private readonly Closure $factory,
    ) {}

    public function connection(?string $name = null): ConnectionAdapterInterface
    {
        return $this->connection ??= ($this->factory)();
    }
}
