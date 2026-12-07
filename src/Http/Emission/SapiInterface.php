<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Emission;

use Middag\WordPress\Http\WpResponseEmitter;

/**
 * The header side of the web SAPI that {@see WpResponseEmitter}
 * writes to: whether headers already left, the status line and one header
 * line. Production uses {@see PhpSapi}; a test records the lines, since PHP
 * ignores `header()` under the CLI.
 *
 * @internal
 */
interface SapiInterface
{
    /**
     * Where output started when headers already left (`file:line`), or null
     * while headers can still be sent.
     */
    public function headersSentAt(): ?string;

    /**
     * Send a full status line (`HTTP/1.1 200 OK`) with its code.
     */
    public function statusLine(string $line, int $code): void;

    /**
     * Send one `Name: value` line; `$replace` false appends. `$code` is the
     * response's status, passed again as Symfony's `sendHeaders()` does, so
     * PHP never rewrites it for a `Location` (302) or a `WWW-Authenticate`
     * (401) header.
     */
    public function header(string $line, bool $replace, int $code): void;

    /**
     * Remove a header queued earlier, while headers can still be sent.
     */
    public function remove(string $name): void;
}
