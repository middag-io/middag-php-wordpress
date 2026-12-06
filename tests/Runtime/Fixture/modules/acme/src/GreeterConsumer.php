<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Fixture\Acme;

/**
 * Receives the accessor by injection; built on every resolution, so a swap
 * reaches it when it is built after the swap.
 *
 * @internal
 */
final readonly class GreeterConsumer
{
    public function __construct(
        public Greeter $greeter,
    ) {}
}
