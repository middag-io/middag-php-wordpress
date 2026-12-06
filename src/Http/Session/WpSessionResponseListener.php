<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Session;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Writes the product's session once, at the end of its outermost handling
 * (WP-013).
 *
 * It acts on the `kernel.response` of depth 0 of the product's own
 * `RequestStack`, whether that handling is the main request or a sub-request
 * (a guest product inside another product's page, a REST batch item), after
 * the framework's `SessionCacheControlListener` (-1000). When the session was
 * started it saves it, then puts the anonymous cookie the storage reports on
 * that response, and makes that response private when the route opted out of
 * the session's cache control and asked for `public` or `s-maxage`. A sub-request's response is never emitted, so for one the
 * cookie leaves through `header()` while headers are not sent yet.
 *
 * @internal
 */
final readonly class WpSessionResponseListener
{
    public const int PRIORITY = -1001;

    public function __construct(
        private WpSessionStorage $storage,
        private RequestStack $requests,
    ) {}

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: self::PRIORITY)]
    public function onKernelResponse(ResponseEvent $event): void
    {
        if ($event->getRequest() !== $this->requests->getMainRequest() || !$this->storage->isStarted()) {
            return;
        }

        $this->storage->save();
        $cookie = $this->storage->pendingCookie();

        if (!$cookie instanceof Cookie) {
            return;
        }

        if ($event->isMainRequest()) {
            $response = $event->getResponse();
            $response->headers->setCookie($cookie);

            // A route that opted out of the session's cache control keeps its
            // directives, but a response carrying a fresh session cookie is
            // never stored by a shared cache.
            if ($response->headers->hasCacheControlDirective('public') || $response->headers->hasCacheControlDirective('s-maxage')) {
                $response->setPrivate();
                $response->headers->removeCacheControlDirective('s-maxage');
            }

            return;
        }

        $this->storage->sendCookie($cookie);
    }
}
