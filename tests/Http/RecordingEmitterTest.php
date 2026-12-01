<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The recording double keeps every value of a repeated header, as the real emitter sends them.
 *
 * @internal
 */
#[CoversNothing]
final class RecordingEmitterTest extends TestCase
{
    #[Test]
    public function repeatedVaryAndSetCookieKeepEveryValueInOrder(): void
    {
        $emitter = new RecordingEmitter();

        $emitter->header('Vary', 'Accept');
        $emitter->header('Vary', 'X-Inertia');
        $emitter->header('Set-Cookie', 'a=1');
        $emitter->header('Set-Cookie', 'b=2');

        self::assertSame(['Accept', 'X-Inertia'], $emitter->headers['Vary']);
        self::assertSame(['a=1', 'b=2'], $emitter->headers['Set-Cookie']);
    }
}
