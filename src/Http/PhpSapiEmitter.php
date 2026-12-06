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

use Closure;
use Middag\WordPress\Http\Contract\ResponseEmitterInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Production {@see ResponseEmitterInterface}: the single home for the native
 * PHP/WordPress output primitives (the status line, `header`,
 * `wp_redirect`, `echo`, `exit`) that the adapter's HTTP pipeline used to inline
 * across InertiaAdapter and AdminRouteRegistrar. The `headers_sent()` guard lives here
 * once, so no caller repeats it.
 *
 * Use one instance per request: it remembers the header names it already sent,
 * so repeated headers such as `Vary` accumulate and `Set-Cookie` never replaces.
 *
 * @internal
 */
final class PhpSapiEmitter implements ResponseEmitterInterface
{
    /**
     * Lower-cased names of the headers this instance already sent, so a second
     * value for the same name appends instead of replacing the first.
     *
     * @var array<string, true>
     */
    private array $sentNames = [];

    /**
     * @var Closure(string, bool): void
     */
    private readonly Closure $sendHeader;

    /**
     * @param null|Closure(string, bool): void $sendHeader receives the `Name: value` line and the replace flag; defaults to PHP's `header()`
     */
    public function __construct(?Closure $sendHeader = null)
    {
        $this->sendHeader = $sendHeader ?? static function (string $line, bool $replace): void {
            header($line, $replace);
        };
    }

    /**
     * Send the status as a full status line, `header($line, true, $code)`.
     * WordPress has often sent one already (`status_header()` in
     * `WP::handle_404()` runs before `template_redirect`), and once a status
     * line was sent with `header()`, PHP keeps it and `http_response_code()`
     * no longer changes what goes out. A line of our own replaces it.
     */
    public function status(int $code): void
    {
        if (headers_sent()) {
            return;
        }

        $text = Response::$statusTexts[$code] ?? '';
        header(rtrim(sprintf('%s %d %s', $this->protocol(), $code, $text)), true, $code);
    }

    public function header(string $name, string $value): void
    {
        if (headers_sent()) {
            return;
        }

        // The first value of a name replaces whatever PHP or WordPress already
        // queued; later values of the same name append. `Set-Cookie` always
        // appends, since each cookie is its own header line.
        $key = strtolower($name);
        $replace = $key !== 'set-cookie' && !isset($this->sentNames[$key]);
        $this->sentNames[$key] = true;

        ($this->sendHeader)($name . ': ' . $value, $replace);
    }

    public function redirect(string $url): void
    {
        wp_redirect($url);
    }

    public function write(string $body): void
    {
        echo $body;
    }

    public function terminate(): never
    {
        exit;
    }

    /**
     * The protocol of the request, as WordPress reads it
     * (`wp_get_server_protocol()`); `HTTP/1.1` outside WordPress.
     */
    private function protocol(): string
    {
        return \function_exists('wp_get_server_protocol') ? wp_get_server_protocol() : 'HTTP/1.1';
    }
}
