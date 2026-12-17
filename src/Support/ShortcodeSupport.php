<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Support;

use Closure;
use Middag\Framework\Shared\Attribute\TrustedOutput;
use ReflectionException;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionObject;
use Stringable;

/**
 * Boundary seam over the WordPress Shortcode API. No-ops outside a WP runtime.
 *
 * @api
 */
final class ShortcodeSupport
{
    /**
     * Register a shortcode whose output is sanitized by default.
     *
     * The handler's output goes through `wp_kses_post()` (via
     * {@see SanitizeSupport::ksesPost()}) before WordPress injects it into the
     * page, so markup outside the post-content allowlist (`<script>`, event
     * handler attributes and the like) is removed. A handler marked with the
     * framework's {@see TrustedOutput} attribute is registered unchanged and
     * answers for its own escaping: a closure or function carrying the
     * attribute, an invokable object whose class or `__invoke()` carries it,
     * or a method callable whose method carries it. A handler whose marking
     * cannot be read is sanitized.
     *
     * A return value that is not a string is cast when it is a scalar or
     * {@see Stringable}, and becomes an empty string otherwise.
     */
    public static function add(string $tag, callable $callback): void
    {
        if (!\function_exists('add_shortcode')) {
            // @codeCoverageIgnoreStart
            return;
            // @codeCoverageIgnoreEnd
        }

        add_shortcode($tag, self::isTrusted($callback) ? $callback : self::sanitizing($callback));
    }

    /**
     * Put back a tag's earlier callable as it was, without the sanitizing
     * wrapper of {@see add()}: the callable was already registered once.
     */
    public static function restore(string $tag, callable $callback): void
    {
        if (!\function_exists('add_shortcode')) {
            // @codeCoverageIgnoreStart
            return;
            // @codeCoverageIgnoreEnd
        }

        add_shortcode($tag, $callback);
    }

    public static function remove(string $tag): void
    {
        if (!\function_exists('remove_shortcode')) {
            // @codeCoverageIgnoreStart
            return;
            // @codeCoverageIgnoreEnd
        }

        remove_shortcode($tag);
    }

    public static function render(string $content): string
    {
        if (!\function_exists('do_shortcode')) {
            // @codeCoverageIgnoreStart
            return $content;
            // @codeCoverageIgnoreEnd
        }

        return do_shortcode($content);
    }

    /**
     * Wrap a handler so its output is filtered with `wp_kses_post()`.
     */
    private static function sanitizing(callable $callback): Closure
    {
        return static function (mixed ...$arguments) use ($callback): string {
            $output = $callback(...$arguments);

            return SanitizeSupport::ksesPost(is_scalar($output) || $output instanceof Stringable ? (string) $output : '');
        };
    }

    /**
     * Whether the handler is marked with #[TrustedOutput]. Fails safe: a
     * handler that cannot be reflected is not trusted.
     */
    private static function isTrusted(callable $callback): bool
    {
        try {
            if ($callback instanceof Closure) {
                return (new ReflectionFunction($callback))->getAttributes(TrustedOutput::class) !== [];
            }

            if (is_object($callback)) {
                $reflection = new ReflectionObject($callback);

                return $reflection->getAttributes(TrustedOutput::class) !== []
                    || $reflection->getMethod('__invoke')->getAttributes(TrustedOutput::class) !== [];
            }

            if (is_array($callback)) {
                return (new ReflectionMethod($callback[0], $callback[1]))->getAttributes(TrustedOutput::class) !== [];
            }

            if (!is_string($callback)) {
                return false;
            }

            $reflection = str_contains($callback, '::')
                ? ReflectionMethod::createFromMethodName($callback)
                : new ReflectionFunction($callback);

            return $reflection->getAttributes(TrustedOutput::class) !== [];
        } catch (ReflectionException) {
            return false;
        }
    }
}
