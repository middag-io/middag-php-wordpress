<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Logging;

use Middag\Framework\Logging\Contract\ActorResolverInterface;
use Middag\Framework\Logging\Contract\OriginResolverInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\InvalidArgumentException;
use Psr\Log\LogLevel;
use stdClass;
use Stringable;
use Throwable;

/**
 * PSR-3 logger that writes one line per record through `error_log()`.
 *
 * The line goes wherever the site's PHP error log goes (`wp-content/debug.log`
 * with `WP_DEBUG_LOG`). It creates no file, raises no PHP error and echoes
 * nothing.
 *
 * Line format: `[<channel>] <LEVEL> <message> | actor=<actor> origin=<origin> | <context JSON>`.
 * Control characters and line breaks in the message, actor and origin are
 * escaped (`\n`, `\r`, `\xNN`), and so is a `|`, the sign between the fields;
 * the context is a single-line JSON document with the same sign escaped. So a
 * request value can forge neither a second line nor another field. A throwable under the
 * `exception` key is written as `<class>: <message> at <file>:<line>` followed
 * by {@see TraceFormatter::format()}; no argument value is ever written.
 *
 * The threshold is `debug` when `$debug` is true and `warning` otherwise.
 *
 * @api
 */
final class WpErrorLogLogger extends AbstractLogger
{
    private const array SEVERITY = [
        LogLevel::DEBUG => 0,
        LogLevel::INFO => 1,
        LogLevel::NOTICE => 2,
        LogLevel::WARNING => 3,
        LogLevel::ERROR => 4,
        LogLevel::CRITICAL => 5,
        LogLevel::ALERT => 6,
        LogLevel::EMERGENCY => 7,
    ];

    public function __construct(
        private readonly string $channel,
        private readonly ActorResolverInterface $actor,
        private readonly OriginResolverInterface $origin,
        private readonly bool $debug = false,
    ) {}

    /**
     * @param array<array-key, mixed> $context
     *
     * @throws InvalidArgumentException when the level is not one of the eight PSR-3 levels
     */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        if (!\is_string($level) || !isset(self::SEVERITY[$level])) {
            throw new InvalidArgumentException(\sprintf('Unknown log level "%s".', get_debug_type($level)));
        }

        $threshold = $this->debug ? self::SEVERITY[LogLevel::DEBUG] : self::SEVERITY[LogLevel::WARNING];

        if (self::SEVERITY[$level] < $threshold) {
            return;
        }

        [$text, $leftover] = $this->interpolate((string) $message, $context);

        $line = \sprintf(
            '[%s] %s %s | actor=%s origin=%s | %s',
            $this->escape($this->channel),
            strtoupper($level),
            $this->escape($text),
            $this->escape($this->actor->resolve()),
            $this->escape($this->origin->resolve()),
            $this->encodeContext($leftover),
        );

        error_log($line);
    }

    /**
     * @param array<array-key, mixed> $context
     *
     * @return array{0: string, 1: array<array-key, mixed>}
     */
    private function interpolate(string $text, array $context): array
    {
        $leftover = $context;

        foreach ($context as $key => $value) {
            $placeholder = '{' . $key . '}';

            // A throwable is Stringable, but its string form carries argument values: never interpolate it.
            if (!str_contains($text, $placeholder) || $value instanceof Throwable) {
                continue;
            }

            // PHP 8.5 warns when it makes the text of NAN by itself.
            if ($value === null || \is_scalar($value) || $value instanceof Stringable) {
                $text = str_replace($placeholder, \is_float($value) && is_nan($value) ? 'NAN' : (string) $value, $text);
                unset($leftover[$key]);
            }
        }

        return [$text, $leftover];
    }

    /**
     * @param array<array-key, mixed> $context
     */
    private function encodeContext(array $context): string
    {
        if (isset($context['exception']) && $context['exception'] instanceof Throwable) {
            $exception = $context['exception'];
            $context['exception'] = \sprintf(
                "%s: %s at %s:%d\n%s",
                $exception::class,
                $exception->getMessage(),
                $exception->getFile(),
                $exception->getLine(),
                TraceFormatter::format($exception),
            );
        }

        $encoded = json_encode(
            $context === [] ? new stdClass() : $this->normalize($context),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        // json_encode() escapes every control character, so the result is one physical line.
        // The only raw line break left is U+0085: json_encode() escapes U+2028 and U+2029.
        return $encoded === false ? '"[context unserializable]"' : str_replace(["\u{0085}", '|'], ['\u0085', '\u007C'], $encoded);
    }

    private function normalize(mixed $value): mixed
    {
        if (\is_array($value)) {
            return array_map($this->normalize(...), $value);
        }

        if (\is_object($value)) {
            return $value instanceof Stringable && !$value instanceof Throwable ? (string) $value : $value::class;
        }

        if (\is_resource($value)) {
            return 'resource';
        }

        return $value;
    }

    private function escape(string $value): string
    {
        $escaped = preg_replace_callback(
            '/[\x00-\x1F\x7F]/',
            static fn (array $m): string => match ($m[0]) {
                "\n" => '\n',
                "\r" => '\r',
                default => \sprintf('\x%02X', \ord($m[0])),
            },
            $value,
        ) ?? '';

        // Unicode line breaks (LS, PS, NEL) split lines in some log viewers.
        // The `|` is the sign between the fields of the line.
        return str_replace(["\u{2028}", "\u{2029}", "\u{0085}", '|'], ['\u2028', '\u2029', '\x85', '\x7C'], $escaped);
    }
}
