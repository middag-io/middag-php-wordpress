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
 * The closed experimental list of WP-006 rule 3, the "Today" list and the
 * public surface of API-STABILITY.md, and the `@experimental` tags in src/
 * agree.
 *
 * A listed type whose class is not coded yet is allowed to be absent from
 * src/; once its file exists it must carry the tag. A tag in src/ on a type
 * the record does not list fails, and so does a list of any other size.
 *
 * @internal
 */
#[CoversNothing]
final class ExperimentalListTest extends TestCase
{
    private const string PREFIX = 'Middag\WordPress\\';

    private const string DECLARATION = '~/\*\*((?:(?!\*/).)*?)\*/\s*(?:#\[[^\]]*\]\s*)*(?:(?:final|abstract|readonly)\s+)*(?:class|interface|trait|enum)\s+(\w+)~s';

    #[Test]
    public function theExperimentalListIsExactlyTheFourTypes(): void
    {
        $recorded = $this->recordedList();
        $tagged = $this->experimentalTypesInSrc();

        self::assertCount(4, $recorded, 'WP-006 rule 3 must list exactly four experimental types');
        self::assertNotEmpty($tagged, 'no @experimental type found: the scan is broken');

        self::assertSame([], array_values(array_diff($tagged, $recorded)), '@experimental in src/ but missing from WP-006 rule 3');

        $coded = array_values(array_filter($recorded, fn (string $type): bool => is_file($this->sourcePath($type))));
        self::assertSame([], array_values(array_diff($coded, $tagged)), 'listed in WP-006 rule 3 and coded, but not @experimental in src/');
    }

    #[Test]
    public function theApiStabilityListsAreTheExperimentalTypesInSrc(): void
    {
        $tagged = $this->experimentalTypesInSrc();

        self::assertSame($tagged, $this->todayList(), 'the "Today" list of API-STABILITY.md differs from the @experimental types in src/');
        self::assertSame($tagged, $this->publicSurfaceExperimentalEntries(), 'the (`@experimental`) entries of "## The public surface" differ from the @experimental types in src/');
    }

    /**
     * @return list<string> types relative to the package namespace, sorted
     */
    private function recordedList(): array
    {
        $record = $this->read('docs/decisions/WP-006-ports-parity-and-promise.md');
        self::assertSame(
            1,
            preg_match('/The closed list of experimental types of this package is ([^.]+)\./', $record, $sentence),
            'WP-006 has no closed experimental list sentence',
        );

        return $this->backticked($sentence[1]);
    }

    /**
     * @return list<string>
     */
    private function todayList(): array
    {
        self::assertSame(
            1,
            preg_match('/^\| `@experimental` \|.*Today: (.+?)\. \|$/m', $this->read('API-STABILITY.md'), $row),
            'API-STABILITY.md has no "Today" list in the @experimental row',
        );

        return $this->backticked($row[1]);
    }

    /**
     * @return list<string>
     */
    private function publicSurfaceExperimentalEntries(): array
    {
        $document = $this->read('API-STABILITY.md');
        $start = strpos($document, "\n## The public surface\n");
        self::assertNotFalse($start, 'API-STABILITY.md has no "## The public surface" section');

        $end = strpos($document, "\n## ", $start + 1);
        $section = substr($document, $start, false === $end ? null : $end - $start);

        preg_match_all('/^- `Middag\\\WordPress\\\([^`]+)` \(`@experimental`\)$/m', $section, $matches);

        $types = $matches[1];
        sort($types);

        return $types;
    }

    /**
     * @return list<string>
     */
    private function experimentalTypesInSrc(): array
    {
        $types = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root() . '/src'));

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }

            $code = (string) file_get_contents($file->getPathname());
            if (1 !== preg_match('/^namespace ([^;]+);/m', $code, $namespace)) {
                continue;
            }

            preg_match_all(self::DECLARATION, $code, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                if (1 === preg_match('/@experimental\b/', $match[1])) {
                    $types[] = substr($namespace[1] . '\\' . $match[2], strlen(self::PREFIX));
                }
            }
        }

        sort($types);

        return array_values(array_unique($types));
    }

    /**
     * @return list<string>
     */
    private function backticked(string $text): array
    {
        preg_match_all('/`([^`]+)`/', $text, $matches);

        $types = $matches[1];
        sort($types);

        return $types;
    }

    private function sourcePath(string $type): string
    {
        return $this->root() . '/src/' . str_replace('\\', '/', $type) . '.php';
    }

    private function read(string $relative): string
    {
        return (string) file_get_contents($this->root() . '/' . $relative);
    }

    private function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
