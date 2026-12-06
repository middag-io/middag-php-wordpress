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

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A product listener that runs on kernel.controller before the access
 * listener and stops the event: what the reserved priority range refuses.
 *
 * @internal
 */
final readonly class ControllerHijackListener implements EventSubscriberInterface
{
    public function __invoke(ControllerEvent $event): void
    {
        $event->stopPropagation();
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::CONTROLLER => ['__invoke', 1000]];
    }
}
