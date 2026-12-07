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

/**
 * PHP's own `headers_sent()` and `header()`.
 *
 * @internal
 */
final class PhpSapi implements SapiInterface
{
    public function headersSentAt(): ?string
    {
        if (!headers_sent($file, $line)) {
            return null;
        }

        return $file === '' ? 'unknown' : $file . ':' . $line;
    }

    public function statusLine(string $line, int $code): void
    {
        header($line, true, $code);
    }

    public function header(string $line, bool $replace, int $code): void
    {
        header($line, $replace, $code);
    }

    public function remove(string $name): void
    {
        if (!headers_sent()) {
            header_remove($name);
        }
    }
}
