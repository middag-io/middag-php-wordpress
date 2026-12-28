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
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Keeps one id for the whole web request: the one that WordPress's own answers
 * and the lines of the log before the kernel already have ({@see WpRequestId}).
 * Outside a web request, the kernel's own stays.
 *
 * @internal
 */
final readonly class WpRequestIdListener
{
    public function __construct(private RequestId $requestId) {}

    public function keep(RequestEvent $event): void
    {
        if ($event->isMainRequest() && WpRequestId::ofAWebRequest()) {
            $this->requestId->set(WpRequestId::current(), $this->requestId->external());
        }
    }
}
