<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Session;

use DateTimeImmutable;
use Middag\WordPress\Security\WpNonceVerifier;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Writes the plugin's session once, at the end of its outermost handling
 * (WP-013).
 *
 * It acts on the `kernel.response` of depth 0 of the plugin's own
 * `RequestStack`, whether that handling is the main request or a sub-request
 * (a guest plugin inside another plugin's page, a REST batch item), after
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
        if (!$event->isMainRequest()) {
            $this->keepASubRequestPrivate($event);
        }

        if ($event->getRequest() !== $this->requests->getMainRequest()) {
            return;
        }

        // A controller may have saved it already: then only its cookie is missing.
        if ($this->storage->isStarted()) {
            $this->storage->save();
        }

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

    /**
     * The framework's `SessionCacheControlListener` runs on the main request
     * only (FW-016), so a sub-request response that used the plugin's session
     * or embeds a nonce the verifier handed out is made private here, as that
     * listener does: `private`, `max-age=0`, `must-revalidate`, no `s-maxage`,
     * an `Expires` of now. A route that opted out of the cache control keeps
     * its directives. The headers reach the client only through the entry's
     * emitter, which sends none once output has started (a block or a
     * shortcode inside a page WordPress already printed).
     */
    private function keepASubRequestPrivate(ResponseEvent $event): void
    {
        $response = $event->getResponse();

        if ($response->headers->get(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER) !== null) {
            $response->headers->remove(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER);

            return;
        }

        if (!$this->storage->isStarted() && $event->getRequest()->attributes->get(WpNonceVerifier::TOKEN_ISSUED_ATTRIBUTE) !== true) {
            return;
        }

        $response->setExpires(new DateTimeImmutable());
        $response->setPrivate();
        $response->setMaxAge(0);
        $response->headers->removeCacheControlDirective('s-maxage');
        $response->headers->addCacheControlDirective('must-revalidate');
    }
}
