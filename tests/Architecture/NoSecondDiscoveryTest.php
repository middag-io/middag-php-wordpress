<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Architecture;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-006 row 46: the framework's `ServiceDiscovery` is the one discovery. No
 * class of `src/` implements `ServiceLoaderInterface`, and nothing lists a
 * directory to find services: the one `scandir()` of `src/` is the container
 * cache pruning its own dump files.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoSecondDiscoveryTest extends TestCase
{
    /** The calls and classes that list a directory. */
    private const array LISTERS = ['glob', 'scandir', 'opendir', 'readdir', 'DirectoryIterator', 'RecursiveDirectoryIterator', 'FilesystemIterator', 'GlobIterator', 'Finder'];

    /** @var array<string, list<string>> file => the listers it may use, for its own files only */
    private const array SANCTIONED = ['Runtime/WpContainerCache.php' => ['scandir'], 'Filesystem/WpPrivateFilesystem.php' => ['scandir']];

    #[Test]
    public function noClassImplementsServiceLoaderInterface(): void
    {
        $implementers = [];
        $listers = [];

        foreach (SourceTokens::all() as $file => $tokens) {
            foreach ($tokens as $i => $token) {
                if (!$token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                    continue;
                }

                $short = (string) preg_replace('/^.*\\\/', '', $token->text);

                if ($short === 'ServiceLoaderInterface') {
                    $implementers[] = $file . ':' . $token->line;
                }

                if (\in_array($short, self::LISTERS, true) && !\in_array($short, self::SANCTIONED[$file] ?? [], true) && SourceTokens::previous($tokens, $i)?->is([T_OBJECT_OPERATOR, T_DOUBLE_COLON]) !== true) {
                    $listers[] = $file . ':' . $token->line . ' ' . $short;
                }
            }
        }

        self::assertSame([], $implementers, 'no class names ServiceLoaderInterface');
        self::assertSame([], $listers, 'no class lists a directory to discover services');
    }
}
