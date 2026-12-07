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

use Middag\WordPress\Http\WpResponseEmitter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A streamed and a file response stream through `sendContent()`: each chunk
 * leaves as the callback writes it, and no output buffer of the emitter
 * collects the body first (WP-007, rule 12).
 *
 * @internal
 */
#[CoversClass(WpResponseEmitter::class)]
final class StreamedResponseEmissionTest extends TestCase
{
    #[Test]
    public function streamedAndBinaryFileResponsesStream(): void
    {
        $sapi = new RecordingEmitter();
        $levels = [];
        $streamed = new StreamedResponse(static function () use (&$levels): void {
            foreach (['alpha', 'beta', 'gamma'] as $chunk) {
                $levels[] = ob_get_level();
                echo $chunk;
            }
        });

        $level = ob_get_level();
        $sapi->capture(static function () use ($sapi, $streamed): void {
            $sapi->emitter()->emit($streamed);
        });

        self::assertSame('alphabetagamma', $sapi->body);
        self::assertSame([$level + 1, $level + 1, $level + 1], $levels, "the chunks go to the caller's buffer, not to one the emitter opened");

        $file = tempnam(sys_get_temp_dir(), 'mdg-emit-');
        self::assertIsString($file);
        file_put_contents($file, 'file content');

        try {
            $sapi->body = '';
            $sapi->capture(static function () use ($sapi, $file): void {
                $sapi->emitter()->emit(new BinaryFileResponse($file));
            });

            self::assertSame('file content', $sapi->body);
        } finally {
            unlink($file);
        }
    }
}
