<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Bus\Fixture;

use Closure;
use Middag\Framework\Bus\Contract\DeliveryTimeInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Asks for more time, as a handler that works in steps does.
 *
 * @internal
 */
#[AsMessageHandler]
final readonly class LongWorkHandler
{
    public function __construct(private DeliveryTimeInterface $time) {}

    public function __invoke(LongWorkCommand $command): void
    {
        $this->time->extend($command->seconds);
        $then = $GLOBALS['__long_work_then'] ?? null;

        if ($then instanceof Closure) {
            $then();
        }
    }
}
