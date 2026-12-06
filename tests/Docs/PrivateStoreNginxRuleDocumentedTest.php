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

/**
 * WP-006 row 8, the protected store: nginx reads no deny file, so the
 * consumer documentation lists the `location` block of the store's area.
 *
 * @internal
 */
#[CoversNothing]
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
}
