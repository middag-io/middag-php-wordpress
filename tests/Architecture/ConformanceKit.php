<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Architecture;

use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/**
 * The kit pieces of FW-024 (every abstract `*ConformanceTestCase` of the
 * framework) and the classes under `tests/` that extend one, found by the
 * class they extend and loaded through the autoloader, never by their
 * directory or their name (WP-006 rule 4).
 *
 * @internal
 */
final class ConformanceKit
{
    /**
     * @return list<class-string> the kit pieces, sorted
     */
    public static function pieces(): array
    {
        $pieces = [];

        foreach (self::declarations(\dirname(__DIR__, 2) . '/vendor/middag-io/framework/src') as $class => $declaration) {
            if ($declaration['abstract'] && str_ends_with($class, 'ConformanceTestCase') && class_exists($class)) {
                $pieces[] = $class;
            }
        }

        sort($pieces);

        return $pieces;
    }

    /**
     * Every class declared under `tests/` whose ancestry reaches a kit piece.
     *
     * @param list<class-string> $pieces
     *
     * @return list<ReflectionClass<object>>
     */
    public static function subclasses(array $pieces): array
    {
        $declared = self::declarations(self::testsDirectory());
        $subclasses = [];

        foreach (array_keys($declared) as $class) {
            // Walk the parents declared under tests/ to the first one outside
            // it, and load the class only when that one is a kit piece or
            // extends one, so no test class with an unloadable parent is read.
            $parent = $declared[$class]['parent'];
            $seen = [];
            while (null !== $parent && isset($declared[$parent]) && !isset($seen[$parent])) {
                $seen[$parent] = true;
                $parent = $declared[$parent]['parent'];
            }

            if (null === $parent || !class_exists($parent) || !self::extendsAPiece($parent, $pieces) || !class_exists($class)) {
                continue;
            }

            $subclasses[] = new ReflectionClass($class);
        }

        usort($subclasses, static fn (ReflectionClass $a, ReflectionClass $b): int => strcmp($a->getName(), $b->getName()));

        return $subclasses;
    }

    public static function testsDirectory(): string
    {
        return \dirname(__DIR__);
    }

    public static function isUnderTests(false|string $file): bool
    {
        return \is_string($file) && str_starts_with((string) realpath($file), realpath(self::testsDirectory()) . '/');
    }

    /**
     * @param list<class-string> $pieces
     */
    private static function extendsAPiece(string $class, array $pieces): bool
    {
        foreach ($pieces as $piece) {
            if ($class === $piece || is_subclass_of($class, $piece)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The classes a directory declares, with their resolved parent.
     *
     * @return array<string, array{parent: ?string, abstract: bool}>
     */
    private static function declarations(string $directory): array
    {
        $declarations = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }

            $tokens = PhpToken::tokenize((string) file_get_contents($file->getPathname()));
            $namespace = '';
            $imports = [];
            $depth = 0;

            foreach ($tokens as $i => $token) {
                if ('{' === $token->text || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                    ++$depth;
                } elseif ('}' === $token->text) {
                    --$depth;
                } elseif ($token->is(T_NAMESPACE)) {
                    $namespace = self::nameAfter($tokens, $i) ?? '';
                    $imports = [];
                } elseif ($token->is(T_USE) && 0 === $depth) {
                    $imports += self::import($tokens, $i);
                } elseif ($token->is(T_CLASS) && !SourceTokens::previous($tokens, $i)?->is(T_NEW)) {
                    $name = self::nameAfter($tokens, $i);
                    if (null === $name) {
                        continue;
                    }

                    $parent = null;
                    for ($j = $i + 1, $n = \count($tokens); $j < $n && '{' !== $tokens[$j]->text; ++$j) {
                        if ($tokens[$j]->is(T_EXTENDS)) {
                            $parent = self::resolve((string) self::nameAfter($tokens, $j), $namespace, $imports);
                        }
                    }

                    $declarations[ltrim($namespace . '\\' . $name, '\\')] = [
                        'parent' => $parent,
                        'abstract' => self::isAbstract($tokens, $i),
                    ];
                }
            }
        }

        return $declarations;
    }

    /**
     * @param list<PhpToken> $tokens
     *
     * @return array<string, string> the imported class keyed by its alias
     */
    private static function import(array $tokens, int $index): array
    {
        $name = null;
        $alias = null;

        for ($i = $index + 1, $n = \count($tokens); $i < $n && ';' !== $tokens[$i]->text; ++$i) {
            if ($tokens[$i]->is([T_FUNCTION, T_CONST]) || '{' === $tokens[$i]->text || ',' === $tokens[$i]->text) {
                return [];
            }

            if ($tokens[$i]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                null === $name ? $name = ltrim($tokens[$i]->text, '\\') : $alias = $tokens[$i]->text;
            }
        }

        if (null === $name) {
            return [];
        }

        $parts = explode('\\', $name);

        return [strtolower($alias ?? end($parts)) => $name];
    }

    /**
     * @param array<string, string> $imports
     */
    private static function resolve(string $name, string $namespace, array $imports): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }

        $parts = explode('\\', $name);
        $first = strtolower($parts[0]);
        if (isset($imports[$first])) {
            $parts[0] = $imports[$first];

            return implode('\\', $parts);
        }

        return ltrim($namespace . '\\' . $name, '\\');
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function nameAfter(array $tokens, int $index): ?string
    {
        $next = SourceTokens::next($tokens, $index);

        return $next instanceof PhpToken && $next->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) ? $next->text : null;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function isAbstract(array $tokens, int $index): bool
    {
        for ($i = $index - 1; $i >= 0; --$i) {
            if ($tokens[$i]->isIgnorable()) {
                continue;
            }

            if ($tokens[$i]->is(T_ABSTRACT)) {
                return true;
            }

            if (!$tokens[$i]->is([T_FINAL, T_READONLY])) {
                return false;
            }
        }

        return false;
    }
}
