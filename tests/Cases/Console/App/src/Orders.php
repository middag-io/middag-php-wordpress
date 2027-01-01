<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Console\App\src;

use RuntimeException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

final class Orders
{
    /** Each order that arrives stays in the place of what failed. */
    #[AsMessageHandler]
    public function keep(Order $order): never
    {
        throw new UnrecoverableMessageHandlingException();
    }

    #[AsMessageHandler]
    public function send(SendOrders $command): never
    {
        // The text of the error is of another system, and may have anything.
        throw new RuntimeException('key k-111 refused');
    }
}
