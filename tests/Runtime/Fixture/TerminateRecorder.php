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
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Records each `kernel.terminate` the kernel dispatches, so a test can prove
 * that `HttpKernel::terminate()` ran for a request.
 *
 * @internal
 */
final class TerminateRecorder implements EventSubscriberInterface
{
    /** @var list<array{0: string, 1: int}> path and status of each terminated request */
    public static array $terminated = [];

    public function __invoke(TerminateEvent $event): void
    {
        self::$terminated[] = [$event->getRequest()->getPathInfo(), $event->getResponse()->getStatusCode()];
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::TERMINATE => '__invoke'];
    }
}
