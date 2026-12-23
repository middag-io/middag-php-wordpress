<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Docs;

use Middag\WordPress\Filesystem\WpPrivateFilesystem;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;

/**
 * WP-006 row 8, the protected store: nginx reads no deny file, so the
 * consumer documentation lists the `location` block of the store's area.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class PrivateStoreNginxRuleDocumentedTest extends TestCase
{
    #[Test]
    public function theDocumentationListsTheLocationBlock(): void
    {
        $doc = (string) file_get_contents(\dirname(__DIR__, 2) . '/API-STABILITY.md');

        self::assertMatchesRegularExpression(
            '/```nginx\s+location ~\* \/wp-content\/uploads\/' . preg_quote(WpPrivateFilesystem::AREA, '/') . '\/ \{\s+deny all;\s+return 403;\s+\}\s+```/',
            $doc,
        );
        self::assertStringContainsString('<uploads basedir>/' . WpPrivateFilesystem::AREA . '/<plugin-slug>-<segment>', $doc);
        // The location prefix still covers the random store names under the area.
        self::assertStringContainsString(WpPrivateFilesystem::SEGMENT_OPTION, $doc);
        self::assertStringContainsString('no confidentiality or integrity', $doc);
    }

    #[Test]
    public function theDocumentationListsTheInertExtensionsAndTheHeaders(): void
    {
        $root = \dirname(__DIR__, 2);

        /** @var list<string> $extensions */
        $extensions = (new ReflectionClassConstant(WpPrivateFilesystem::class, 'STORED_EXTENSIONS'))->getValue();
        $list = implode(', ', array_map(static fn (string $extension): string => '`' . $extension . '`', \array_slice($extensions, 0, -1))) . ' and `' . $extensions[array_key_last($extensions)] . '`';

        foreach (['API-STABILITY.md', 'docs/decisions/WP-006-ports-parity-and-promise.md'] as $file) {
            $doc = (string) preg_replace('/\s+/', ' ', (string) file_get_contents($root . '/' . $file));

            // The exact list, in the order of the class, in the store section and in the consumer impact.
            self::assertGreaterThanOrEqual(2, substr_count($doc, $list), $file . ': ' . $list);
            self::assertStringContainsString('`X-Content-Type-Options: nosniff`', $doc, $file);
            self::assertStringContainsString('`Content-Disposition: attachment`', $doc, $file);
            self::assertStringNotContainsString('or a page extension', $doc, $file);
        }

        $readme = (string) preg_replace('/\s+/', ' ', (string) file_get_contents($root . '/README.md'));
        self::assertStringContainsString($list, $readme);
    }
}
