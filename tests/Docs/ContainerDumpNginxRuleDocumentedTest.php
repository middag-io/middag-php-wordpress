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

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-011, "Compiled container and its dump", control b: nginx reads neither
 * deny file, so the consumer documentation lists the `location` block.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class ContainerDumpNginxRuleDocumentedTest extends TestCase
{
    #[Test]
    public function theDocumentationListsTheLocationBlock(): void
    {
        $doc = (string) file_get_contents(\dirname(__DIR__, 2) . '/API-STABILITY.md');

        self::assertMatchesRegularExpression(
            '/```nginx\s+location ~\* \/wp-content\/uploads\/middaglib-cache\/ \{\s+deny all;\s+return 403;\s+\}\s+```/',
            $doc,
        );
        self::assertStringContainsString('<uploads basedir>/middaglib-cache/<plugin-slug>/container', $doc);
    }
}
