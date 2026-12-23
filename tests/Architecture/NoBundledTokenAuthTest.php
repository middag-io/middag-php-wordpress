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

use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Architecture guard: the library must not bundle application-token / JWT
 * authentication. That flow (issue/verify/refresh access + refresh tokens,
 * org/roles/scopes claims) is consumer code: a token plugin authenticates
 * through WordPress's `determine_current_user`, and the plugin's
 * `bearerTokenCheck` tells the authenticator it did (WP-008, rule 7). It must
 * never regress back into this Apache-2.0 library.
 *
 * The guard is a source scan for the `Firebase\JWT` dependency (the token codec)
 * — the concrete tell of bundled token auth.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoBundledTokenAuthTest extends TestCase
{
    #[Test]
    #[DataProvider('sourceFileProvider')]
    public function sourceFileDoesNotBundleJwtTokenAuth(string $path): void
    {
        $contents = (string) file_get_contents($path);

        self::assertStringNotContainsString(
            'Firebase\JWT',
            $contents,
            sprintf(
                '%s references Firebase\JWT — app-token/JWT logic is consumer code behind determine_current_user, never in this OSS library.',
                basename($path),
            ),
        );
    }

    /**
     * Every PHP source file under src/.
     *
     * @return array<string, array{string}>
     */
    public static function sourceFileProvider(): array
    {
        $root = dirname(__DIR__, 2) . '/src';
        $files = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $files[$file->getPathname()] = [$file->getPathname()];
        }

        ksort($files);

        return $files;
    }
}
