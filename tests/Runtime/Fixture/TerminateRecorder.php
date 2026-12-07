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

use Middag\WordPress\Tests\Http\RecordingEmitter;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Throwable;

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

    /** @var list<Request> each terminated request */
    public static array $requests = [];

    /** When set, the next terminate throws it after recording. */
    public static ?Throwable $failure = null;

    public function __invoke(TerminateEvent $event): void
    {
        self::$terminated[] = [$event->getRequest()->getPathInfo(), $event->getResponse()->getStatusCode()];
        self::$requests[] = $event->getRequest();
        RecordingEmitter::$events[] = 'terminate';

        if (self::$failure instanceof Throwable) {
            $failure = self::$failure;
            self::$failure = null;

            throw $failure;
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::TERMINATE => '__invoke'];
    }
}
