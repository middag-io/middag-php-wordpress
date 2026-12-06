<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Runtime;

use Closure;
use Middag\WordPress\Support\HookSupport;
use Middag\WordPress\Support\ShortcodeSupport;
use ReflectionClass;
use ReflectionException;
use ReflectionFunction;
use ReflectionMethod;
use WP_Hook;

/**
 * The hooks and shortcodes before a boot, so a failed boot can take back
 * what it added (WP-011, "Hook snapshot").
 *
 * The hooks are recorded as the set of `(hook name, priority, callback id)`,
 * the id being WordPress's own `_wp_filter_build_unique_id()`. A copy of the
 * `$wp_filter` array would not do: it shares the `WP_Hook` objects, so the
 * difference would be empty. The shortcodes are recorded as the map of
 * `$shortcode_tags` from tag to callable.
 *
 * @internal
 */
final readonly class WpHookSnapshot
{
    /**
     * @param array<string, true>     $hooks      keys of the set, see {@see key()}
     * @param array<string, callable> $shortcodes
     */
    private function __construct(
        private array $hooks,
        private array $shortcodes,
    ) {}

    public static function take(): self
    {
        $hooks = [];

        foreach (self::callbacks() as $key => $entry) {
            $hooks[$key] = true;
        }

        return new self($hooks, self::shortcodeTags());
    }

    /**
     * Remove every hook added since the snapshot whose callable is defined in
     * a file under one of the directories; remove every shortcode tag added
     * since under the same rule, and restore a tag the boot overwrote.
     * A callable whose file cannot be known (an internal one) stays.
     *
     * @param list<string> $directories
     */
    public function revert(array $directories): void
    {
        foreach (self::callbacks() as $key => [$hook, $priority, $callback]) {
            if (isset($this->hooks[$key]) || !$this->isDefinedUnder($callback, $directories)) {
                continue;
            }

            HookSupport::removeFilter($hook, $callback, $priority);
        }

        foreach (self::shortcodeTags() as $tag => $callback) {
            $previous = $this->shortcodes[$tag] ?? null;

            if ($previous === $callback || !$this->isDefinedUnder($callback, $directories)) {
                continue;
            }

            if ($previous === null) {
                ShortcodeSupport::remove($tag);
            } else {
                ShortcodeSupport::restore($tag, $previous);
            }
        }
    }

    /**
     * The file a callable is defined in, by its shape: the function's file
     * for a closure or a function name; the file of the method's declaring
     * class for `[object or class, method]`, `'Class::method'` and an
     * invokable object. Null for an internal callable or one that cannot be
     * reflected.
     */
    public static function fileOf(mixed $callable): ?string
    {
        try {
            $reflection = match (true) {
                $callable instanceof Closure => new ReflectionFunction($callable),
                \is_string($callable) && str_contains($callable, '::') => ReflectionMethod::createFromMethodName($callable),
                \is_string($callable) => new ReflectionFunction($callable),
                \is_array($callable) && \count($callable) === 2 && (\is_object($callable[0]) || \is_string($callable[0])) && \is_string($callable[1]) => new ReflectionMethod($callable[0], $callable[1]),
                \is_object($callable) && method_exists($callable, '__invoke') => new ReflectionMethod($callable, '__invoke'),
                default => null,
            };
        } catch (ReflectionException) {
            return null;
        }

        if ($reflection === null) {
            return null;
        }

        $file = $reflection instanceof ReflectionMethod
            ? $reflection->getDeclaringClass()->getFileName()
            : $reflection->getFileName();

        return $file === false ? null : $file;
    }

    /**
     * Whether a file lies under a directory: both sides through `realpath()`,
     * the file starting with the directory and a separator, so a sibling with
     * the same prefix never matches.
     */
    public static function isUnder(string $file, string $directory): bool
    {
        $realFile = realpath($file);
        $realDirectory = realpath($directory);

        if ($realFile === false || $realDirectory === false) {
            return false;
        }

        return str_starts_with($realFile, rtrim($realDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
    }

    /**
     * The directory the library's classes were loaded from, whatever vendor
     * directory this copy lives in.
     */
    public static function libraryDirectory(): string
    {
        return \dirname((string) (new ReflectionClass(WpKernel::class))->getFileName(), 2);
    }

    /**
     * @param list<string> $directories
     */
    private function isDefinedUnder(mixed $callable, array $directories): bool
    {
        $file = self::fileOf($callable);

        if ($file === null) {
            return false;
        }

        foreach ($directories as $directory) {
            if (self::isUnder($file, $directory)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, array{string, int, callable}> keyed by {@see key()}
     */
    private static function callbacks(): array
    {
        $filters = $GLOBALS['wp_filter'] ?? [];
        $entries = [];

        if (!\is_array($filters)) {
            return [];
        }

        foreach ($filters as $hook => $wpHook) {
            if (!$wpHook instanceof WP_Hook) {
                continue;
            }

            foreach ($wpHook->callbacks as $priority => $callbacks) {
                foreach ($callbacks as $id => $entry) {
                    $entries[self::key((string) $hook, (int) $priority, (string) $id)] = [(string) $hook, (int) $priority, $entry['function']];
                }
            }
        }

        return $entries;
    }

    /**
     * @return array<string, callable>
     */
    private static function shortcodeTags(): array
    {
        $tags = $GLOBALS['shortcode_tags'] ?? [];

        if (!\is_array($tags)) {
            return [];
        }

        return array_filter($tags, \is_callable(...));
    }

    private static function key(string $hook, int $priority, string $id): string
    {
        return $hook . "\0" . $priority . "\0" . $id;
    }
}
