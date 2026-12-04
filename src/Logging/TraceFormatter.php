<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Logging;

use Throwable;

/**
 * Renders a throwable's trace without ever reading an argument value.
 *
 * Layout per frame: `#<n> <file>(<line>): <Class><type><function>()`. A frame's
 * `args` entry is never read, so the output does not depend on
 * `zend.exception_ignore_args`. Previous throwables follow under
 * `Caused by <class>: <message>` with the same layout.
 *
 * @internal
 */
final class TraceFormatter
{
    private const int MAX_PREVIOUS = 10;

    private function __construct() {}

    public static function format(Throwable $throwable, int $maxFrames = 30): string
    {
        $maxFrames = max(0, $maxFrames);
        $lines = self::frames($throwable, $maxFrames);

        $previous = $throwable->getPrevious();
        $depth = 0;

        while ($previous instanceof Throwable && $depth < self::MAX_PREVIOUS) {
            $lines[] = \sprintf(
                'Caused by %s: %s at %s:%d',
                $previous::class,
                self::oneLine($previous->getMessage()),
                self::oneLine($previous->getFile()),
                $previous->getLine(),
            );

            array_push($lines, ...self::frames($previous, $maxFrames));

            $previous = $previous->getPrevious();
            ++$depth;
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    private static function frames(Throwable $throwable, int $maxFrames): array
    {
        $trace = $throwable->getTrace();
        $total = \count($trace);
        $lines = [];

        foreach ($trace as $index => $frame) {
            if ($index >= $maxFrames) {
                $lines[] = \sprintf('… %d more frames', $total - $maxFrames);

                break;
            }

            // Only the location and the callable name are read; `args` is never touched.
            $file = isset($frame['file']) ? self::oneLine($frame['file']) : '[internal function]';
            $line = isset($frame['file'], $frame['line']) ? '(' . $frame['line'] . ')' : '';

            $lines[] = \sprintf(
                '#%d %s%s: %s%s%s()',
                $index,
                $file,
                $line,
                $frame['class'] ?? '',
                $frame['type'] ?? '',
                $frame['function'],
            );
        }

        return $lines;
    }

    private static function oneLine(string $value): string
    {
        return preg_replace_callback(
            '/[\x00-\x1F\x7F]/',
            static fn (array $m): string => match ($m[0]) {
                "\n" => '\n',
                "\r" => '\r',
                default => \sprintf('\x%02X', \ord($m[0])),
            },
            $value,
        ) ?? '';
    }
}
