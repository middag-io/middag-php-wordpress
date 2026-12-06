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
use SplFileInfo;

/**
 * The PHP files of `src/` and their tokens, for the architecture tests.
 *
 * @internal
 */
final class SourceTokens
{
    /**
     * @return array<string, list<PhpToken>> tokens keyed by the path relative to `src/`
     */
    public static function all(): array
    {
        $root = \dirname(__DIR__, 2) . '/src/';
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $files[substr($file->getPathname(), \strlen($root))] = PhpToken::tokenize((string) file_get_contents($file->getPathname()));
            }
        }

        ksort($files);

        return $files;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    public static function next(array $tokens, int $index): ?PhpToken
    {
        for ($i = $index + 1, $n = \count($tokens); $i < $n; ++$i) {
            if (!$tokens[$i]->isIgnorable()) {
                return $tokens[$i];
            }
        }

        return null;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    public static function previous(array $tokens, int $index): ?PhpToken
    {
        for ($i = $index - 1; $i >= 0; --$i) {
            if (!$tokens[$i]->isIgnorable()) {
                return $tokens[$i];
            }
        }

        return null;
    }
}
