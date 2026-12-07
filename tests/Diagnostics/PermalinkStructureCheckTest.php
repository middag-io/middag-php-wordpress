<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Diagnostics;

use Middag\WordPress\Diagnostics\Enum\CheckStatus;
use Middag\WordPress\Diagnostics\PermalinkStructureCheck;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-008, plain permalinks: the boot report and `doctor` warn when the plugin
 * has front routes and the site uses plain permalinks, under which WordPress
 * matches no rewrite rule.
 *
 * @internal
 */
#[CoversClass(PermalinkStructureCheck::class)]
final class PermalinkStructureCheckTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_options']);
    }

    #[Test]
    public function reportsPlainPermalinksWithFrontRoutes(): void
    {
        $GLOBALS['__wp_test_options'] = ['permalink_structure' => ''];

        $result = (new PermalinkStructureCheck(static fn (): int => 2))->run();

        self::assertSame(CheckStatus::Warn, $result->status);
        self::assertStringContainsString('Plain permalinks', $result->message);
        self::assertStringContainsString('2 front route(s)', $result->message);
    }

    #[Test]
    public function passesWithPrettyPermalinksOrWithoutFrontRoutes(): void
    {
        $GLOBALS['__wp_test_options'] = ['permalink_structure' => '/%postname%/'];
        self::assertSame(CheckStatus::Pass, (new PermalinkStructureCheck(static fn (): int => 2))->run()->status);

        $GLOBALS['__wp_test_options'] = ['permalink_structure' => ''];
        self::assertSame(CheckStatus::Pass, (new PermalinkStructureCheck(static fn (): int => 0))->run()->status, 'a plugin with no front route does not depend on permalinks');
        self::assertSame(PermalinkStructureCheck::NAME, (new PermalinkStructureCheck(static fn (): int => 0))->name());
    }
}
