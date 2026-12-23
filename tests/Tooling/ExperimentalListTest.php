<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Tooling;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The package has no experimental tier (WP-006, amendment of 2026-12-07):
 * every type is `@api` or `@internal`. This guard fails when an
 * `@experimental` tag appears anywhere in a file of src/, or when
 * API-STABILITY.md lists an experimental level or an experimental entry.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class ExperimentalListTest extends TestCase
{
    private const string DECLARATION = '~/\*\*((?:(?!\*/).)*?)\*/\s*(?:#\[[^\]]*\]\s*)*(?:(?:final|abstract|readonly)\s+)*(?:class|interface|trait|enum)\s+(\w+)~s';

    #[Test]
    public function noTypeInSrcIsTaggedExperimental(): void
    {
        self::assertSame([], $this->experimentalTypesIn($this->root() . '/src'), 'the experimental tier is retired: tag these types @api or @internal');
    }

    #[Test]
    public function noFileInSrcCarriesTheExperimentalTag(): void
    {
        // Every docblock, not only the class one: a method or a property
        // tagged @experimental fails too.
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root() . '/src'));

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ('php' === $file->getExtension() && 1 === preg_match('/@experimental\b/', (string) file_get_contents($file->getPathname()))) {
                $files[] = substr($file->getPathname(), \strlen($this->root()) + 1);
            }
        }

        sort($files);

        self::assertSame([], $files, 'the experimental tier is retired: no @experimental tag in src/');
    }

    #[Test]
    public function apiStabilityListsNoExperimentalLevelOrEntry(): void
    {
        $document = (string) file_get_contents($this->root() . '/API-STABILITY.md');

        self::assertDoesNotMatchRegularExpression('/^\| `@experimental` \|/m', $document, 'API-STABILITY.md still has an @experimental level');
        self::assertDoesNotMatchRegularExpression('/^- `Middag\\\WordPress\\\[^`]+` \(`@experimental`\)$/m', $document, 'API-STABILITY.md still lists an @experimental entry');
    }

    #[Test]
    public function theScanFindsAnExperimentalTagOnAFixture(): void
    {
        self::assertSame(['MarkedExperimental'], $this->experimentalTypesIn(__DIR__ . '/Fixture/Stability'));
    }

    /**
     * @return list<string> short names of the types tagged `@experimental`, sorted
     */
    private function experimentalTypesIn(string $directory): array
    {
        $types = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }

            preg_match_all(self::DECLARATION, (string) file_get_contents($file->getPathname()), $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                if (1 === preg_match('/@experimental\b/', $match[1])) {
                    $types[] = $match[2];
                }
            }
        }

        sort($types);

        return array_values(array_unique($types));
    }

    private function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
