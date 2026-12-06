<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Security;

use Middag\Framework\Http\Inertia\XsrfCookieListener;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Removes the `XSRF-TOKEN` cookie from every response (WP-004, rule 14).
 *
 * The framework's {@see XsrfCookieListener} writes the cookie with the page
 * token at priority -100. Its name is fixed, so two plugins on one site would
 * overwrite each other's token, and on REST its value never validates. This
 * listener runs after it, at -150, on the main request and every
 * sub-request, and removes the cookie with `ResponseHeaderBag::removeCookie()`.
 * A client reads the token from the `csrfToken` prop or the `X-WP-Nonce`
 * header. The request attribute that carries the token is never touched.
 *
 * @internal
 */
final readonly class WpXsrfCookieGuard
{
    public const int PRIORITY = -150;

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: self::PRIORITY)]
    public function __invoke(ResponseEvent $event): void
    {
        $headers = $event->getResponse()->headers;

        foreach ($headers->getCookies() as $cookie) {
            if ($cookie->getName() === XsrfCookieListener::COOKIE) {
                $headers->removeCookie($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
            }
        }
    }
}
