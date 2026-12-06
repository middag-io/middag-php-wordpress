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

/**
 * Production {@see ResponseEmitterInterface}: the single home for the native
 * PHP/WordPress output primitives (`http_response_code`, `header`,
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

    public function status(int $code): void
    {
        if (!headers_sent()) {
            http_response_code($code);
        }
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
}
