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
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Records the type of each request a plugin's framework kernel handles, under
 * the plugin's component, so a test can tell the serving plugin's main
 * request from a guest's sub-request.
 *
 * @internal
 */
final class RequestTypeRecorder implements EventSubscriberInterface
{
    /** @var list<array{0: string, 1: string}> component and `main` or `sub` */
    public static array $handled = [];

    public function __construct(private readonly string $component) {}

    public function __invoke(RequestEvent $event): void
    {
        self::$handled[] = [$this->component, $event->getRequestType() === HttpKernelInterface::MAIN_REQUEST ? 'main' : 'sub'];
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['__invoke', 4096]];
    }
}
