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

use Middag\Framework\Http\Contract\ResponseEmitterInterface;
use Middag\WordPress\Http\Emission\PhpSapi;
use Middag\WordPress\Http\Emission\SapiInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The response emitter of WordPress (WP-007, rules 11 and 12).
 *
 * WordPress queues headers before a plugin runs (`nocache_headers()`, the
 * admin `Content-Type`, `WP::send_headers()`) and may already have sent a
 * status line (`status_header()` in `WP::handle_404()`), so the emitter:
 *
 * - sends a status line of its own, which replaces the one WordPress sent;
 *   `http_response_code()` alone would not change a line already sent with
 *   `header()`;
 * - sends the first value of each header with replace and the later ones
 *   appended, and always appends `Set-Cookie`, so one `Cache-Control` leaves;
 * - writes the body through `sendContent()`, so a streamed or file response
 *   streams and the response is never cast to a string;
 * - never calls `send()`, `fastcgi_finish_request()` or `flush()`: WordPress
 *   owns the end of the request;
 * - with headers already sent, skips the status, headers and cookies, still
 *   writes the body, and logs one warning (at debug in the admin shell, where
 *   the state is expected).
 *
 * @api
 */
final readonly class WpResponseEmitter implements ResponseEmitterInterface
{
    private SapiInterface $sapi;

    /**
     * @param null|SapiInterface $sapi @internal the header side of the SAPI; PHP's own by default
     */
    public function __construct(
        private ?LoggerInterface $logger = null,
        private bool $inAdminShell = false,
        ?SapiInterface $sapi = null,
    ) {
        $this->sapi = $sapi ?? new PhpSapi();
    }

    public function emit(Response $response): void
    {
        $this->emitHeaders($response);
        $this->emitBody($response);
    }

    /**
     * Status, headers and cookies only: the header half of the admin render
     * split on `admin_init` (WP-007, rule 13).
     */
    public function emitHeaders(Response $response): void
    {
        $sentAt = $this->sapi->headersSentAt();

        if ($sentAt !== null) {
            $context = ['location' => $sentAt, 'status' => $response->getStatusCode()];

            if ($this->inAdminShell) {
                $this->logger?->debug('Headers were already sent at {location}; the status, headers and cookies of the response were not emitted.', $context);
            } else {
                $this->logger?->warning('Headers were already sent at {location}; the status, headers and cookies of the response were not emitted.', $context);
            }

            return;
        }

        $code = $response->getStatusCode();
        $this->sapi->statusLine(rtrim(\sprintf('%s %d %s', $this->protocol(), $code, Response::$statusTexts[$code] ?? '')), $code);

        foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            $first = true;

            foreach ($values as $value) {
                $this->sapi->header($name . ': ' . $value, $first);
                $first = false;
            }
        }

        foreach ($response->headers->getCookies() as $cookie) {
            $this->sapi->header('Set-Cookie: ' . $cookie, false);
        }
    }

    /**
     * The body only, through `sendContent()`.
     */
    public function emitBody(Response $response): void
    {
        $response->sendContent();
    }

    /**
     * The protocol of the request as WordPress reads it; `HTTP/1.1` outside
     * WordPress.
     */
    private function protocol(): string
    {
        return \function_exists('wp_get_server_protocol') ? wp_get_server_protocol() : 'HTTP/1.1';
    }
}
