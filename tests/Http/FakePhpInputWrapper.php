<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http;

/**
 * Test-only `php://` stream wrapper that serves `php://input` from a string and
 * refuses every other `php://` target. Registered per test, never globally.
 *
 * @internal
 */
final class FakePhpInputWrapper
{
    /** @var null|resource */
    public $context;

    private static string $body = '';

    private int $position = 0;

    public static function register(string $body): void
    {
        self::$body = $body;
        stream_wrapper_unregister('php');
        stream_wrapper_register('php', self::class);
    }

    public static function restore(): void
    {
        if (\in_array('php', stream_get_wrappers(), true)) {
            @stream_wrapper_unregister('php');
        }

        @stream_wrapper_restore('php');
        self::$body = '';
    }

    public function stream_open(string $path): bool
    {
        if ('php://input' !== $path) {
            return false;
        }

        $this->position = 0;

        return true;
    }

    public function stream_read(int $count): false|string
    {
        $chunk = substr(self::$body, $this->position, $count);
        $this->position += \strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= \strlen(self::$body);
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return ['size' => \strlen(self::$body)];
    }

    public function stream_set_option(): bool
    {
        return false;
    }

    public function stream_close(): void {}
}
