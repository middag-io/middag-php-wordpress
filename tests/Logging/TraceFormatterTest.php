<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Logging;

use Middag\WordPress\Logging\TraceFormatter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * @internal
 */
#[CoversClass(TraceFormatter::class)]
final class TraceFormatterTest extends TestCase
{
    private false|string $previousIgnoreArgs = false;

    private false|string $previousParamMaxLen = false;

    protected function setUp(): void
    {
        $this->previousIgnoreArgs = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        $this->previousParamMaxLen = ini_get('zend.exception_string_param_max_len');
        ini_set('zend.exception_string_param_max_len', '15');
    }

    protected function tearDown(): void
    {
        ini_set('zend.exception_ignore_args', (string) $this->previousIgnoreArgs);
        ini_set('zend.exception_string_param_max_len', (string) $this->previousParamMaxLen);
    }

    #[Test]
    public function neverPrintsArguments(): void
    {
        $throwable = $this->thrownWithSecret('s3cr3t');

        // The test must not pass vacuously: the argument really is in the native trace.
        self::assertStringContainsString('s3cr3t', $throwable->getTraceAsString());

        $out = TraceFormatter::format($throwable);

        self::assertStringNotContainsString('s3cr3t', $out);
        self::assertStringContainsString('thrownWithSecret()', $out);
        self::assertMatchesRegularExpression('/^#0 .+\(\d+\): .+->thrower\(\)$/m', $out);
    }

    #[Test]
    public function followsPrevious(): void
    {
        $inner = $this->thrownWithSecret('s3cr3t-inner');
        $outer = new RuntimeException('outer failed', 0, $inner);

        self::assertStringContainsString('s3cr3t-inner', $inner->getTraceAsString());

        $out = TraceFormatter::format($outer);

        self::assertStringContainsString('Caused by RuntimeException: boom at ', $out);
        self::assertStringContainsString('thrownWithSecret()', $out);
        self::assertStringNotContainsString('s3cr3t-inner', $out);
    }

    #[Test]
    public function capsFrames(): void
    {
        $throwable = $this->deep(12);
        $total = \count($throwable->getTrace());
        self::assertGreaterThan(5, $total);

        $out = TraceFormatter::format($throwable, 5);
        $lines = explode("\n", $out);

        self::assertCount(6, $lines);
        self::assertSame(\sprintf('… %d more frames', $total - 5), $lines[5]);
        self::assertStringStartsWith('#4 ', $lines[4]);
        self::assertStringNotContainsString('#5 ', $out);

        self::assertStringNotContainsString('more frames', TraceFormatter::format($throwable, $total));
    }

    #[Test]
    public function aLineBreakInAPreviousMessageCannotForgeAFrame(): void
    {
        $out = TraceFormatter::format(new RuntimeException('outer', 0, new RuntimeException("a\n#9 forged")));

        self::assertStringContainsString('a\n#9 forged', $out);
        self::assertStringNotContainsString("\n#9 forged", $out);
    }

    #[Test]
    public function controlBytesInClassNamesAndUnicodeLineBreaksAreEscaped(): void
    {
        // An anonymous class name carries a NUL byte.
        $previous = new class('x') extends RuntimeException {};
        self::assertStringContainsString("\0", $previous::class);

        $holder = new class {
            public function fail(): never
            {
                throw new RuntimeException("a\u{2028}b\u{2029}c\u{0085}d");
            }
        };

        try {
            $holder->fail();
        } catch (RuntimeException $runtimeException) {
            $out = TraceFormatter::format(new RuntimeException('outer', 0, new class("p\u{2028}q") extends RuntimeException {}));
            $frames = TraceFormatter::format($runtimeException);
        }

        self::assertStringNotContainsString("\0", $out);
        self::assertStringContainsString('\x00', $out);
        self::assertStringNotContainsString("\u{2028}", $out);
        self::assertStringContainsString('p\u2028q', $out);
        self::assertStringNotContainsString("\0", $frames);
        self::assertStringContainsString('\x00', $frames);
    }

    private function thrownWithSecret(string $secret): Throwable
    {
        try {
            $this->thrower($secret);
        } catch (RuntimeException $runtimeException) {
            return $runtimeException;
        }
    }

    private function thrower(string $password): never
    {
        unset($password);

        throw new RuntimeException('boom');
    }

    private function deep(int $n): Throwable
    {
        try {
            $this->recurse($n);
        } catch (RuntimeException $runtimeException) {
            return $runtimeException;
        }
    }

    private function recurse(int $n): never
    {
        if ($n === 0) {
            throw new RuntimeException('deep');
        }

        $this->recurse($n - 1);
    }
}
