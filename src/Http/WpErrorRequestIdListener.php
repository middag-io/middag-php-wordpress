<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http;

use Middag\Framework\Observability\RequestId;
use stdClass;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * An error that a controller answers says the id of the request in its body, as
 * the ones of the renderer do. It is the id of the header, which the listener of
 * the framework wrote before. Any other body is left as it is.
 *
 * @internal
 */
final readonly class WpErrorRequestIdListener
{
    public const int PRIORITY = -512;

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: self::PRIORITY)]
    public function __invoke(ResponseEvent $event): void
    {
        $response = $event->getResponse();

        if (!$response instanceof JsonResponse || $response->getStatusCode() < Response::HTTP_BAD_REQUEST) {
            return;
        }

        $id = $response->headers->get(RequestId::HEADER);
        $body = json_decode((string) $response->getContent());

        // The envelope of the framework (`success`, `error`, `message`).
        if ($id !== null && $body instanceof stdClass && ($body->success ?? null) === false && \is_string($body->error ?? null) && !isset($body->request)) {
            $body->request = $id;
            $response->setData($body);
        }
    }
}
