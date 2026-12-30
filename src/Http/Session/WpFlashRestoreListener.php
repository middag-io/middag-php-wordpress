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

use JsonSerializable;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Session\FlashShareListener;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Flash\AutoExpireFlashBag;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use WeakMap;

/**
 * A flash message is consumed by the response that shows it (WP-013,
 * "Flash and validation errors").
 *
 * The framework's {@see FlashShareListener} (`kernel.request`, 120) reads the
 * `FlashBag` into the `flash` prop on every main request. This listener
 * notes, right after it, what the prop received for this request, and, when
 * the response shows no page (a redirect such as the 303 of a form post, a
 * 409 that sends the browser to a full visit, a JSON answer), puts those
 * messages back in front of the ones the request added, before the session
 * is written. Two `add('success')` in consecutive
 * posts therefore reach the next page as one list. A page is an HTML response
 * or an Inertia response (`X-Inertia`). An `AutoExpireFlashBag` gives its
 * messages to one request alone, so nothing is put back. It only reads the
 * Inertia state, which the framework's listener writes (WP-011).
 *
 * @internal
 */
final readonly class WpFlashRestoreListener
{
    /** Right after the framework's flash share. */
    public const int READ_PRIORITY = 119;

    /** Before the session is written (-1001). */
    public const int RESTORE_PRIORITY = -999;

    /** @var WeakMap<Request, array<string, list<mixed>>> */
    private WeakMap $read;

    public function __construct()
    {
        $this->read = new WeakMap();
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: self::READ_PRIORITY)]
    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $levels = $this->levels(InertiaManager::getShared()['flash'] ?? null);

        if ($levels !== []) {
            $this->read[$event->getRequest()] = $levels;
        }
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: self::RESTORE_PRIORITY)]
    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $read = $this->read[$request] ?? [];
        unset($this->read[$request]);

        if ($read === [] || !$event->isMainRequest() || $this->showsAPage($event->getResponse()) || !$request->hasSession()) {
            return;
        }

        $session = $request->getSession();

        if (!$session instanceof FlashBagAwareSessionInterface) {
            return;
        }

        $bag = $session->getFlashBag();

        if ($bag instanceof AutoExpireFlashBag) {
            return;
        }

        $added = $bag->all();

        foreach ($read as $level => $messages) {
            $bag->set($level, [...$messages, ...($added[$level] ?? [])]);
            unset($added[$level]);
        }

        foreach ($added as $level => $messages) {
            $bag->set($level, $messages);
        }
    }

    private function showsAPage(Response $response): bool
    {
        // With `X-Inertia-Location` the browser goes to that address, and shows nothing of this answer.
        if ($response->isRedirection() || $response->headers->get('X-Inertia-Location') !== null) {
            return false;
        }

        $type = strtolower((string) $response->headers->get('Content-Type', ''));

        return $response->headers->get('X-Inertia') !== null || $type === '' || str_contains($type, 'html');
    }

    /**
     * The messages of the `flash` prop, by level.
     *
     * @return array<string, list<mixed>>
     */
    private function levels(mixed $flash): array
    {
        $data = $flash instanceof JsonSerializable ? $flash->jsonSerialize() : null;
        $levels = [];

        foreach (\is_array($data) || \is_object($data) ? (array) $data : [] as $level => $messages) {
            if (\is_string($level) && \is_array($messages) && $messages !== []) {
                $levels[$level] = array_values($messages);
            }
        }

        return $levels;
    }
}
