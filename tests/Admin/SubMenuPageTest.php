<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Admin;

use Middag\WordPress\Admin\SubMenuPage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-008, rule 10: a sub-page carries a domain capability key, and a null key
 * is the main page's.
 *
 * @internal
 */
#[CoversClass(SubMenuPage::class)]
final class SubMenuPageTest extends TestCase
{
    #[Test]
    public function constructorExposesSlugSuffixAndTitles(): void
    {
        $page = new SubMenuPage('things', 'Things', 'Things Menu');

        self::assertSame('things', $page->slugSuffix);
        self::assertSame('Things', $page->pageTitle);
        self::assertSame('Things Menu', $page->menuTitle);
        self::assertSame('/', $page->routeBase);
    }

    #[Test]
    public function aNullKeyInheritsTheMainPageKey(): void
    {
        // Null is the marker the registrar reads as "the main page's key"
        // (AdminRouteRegistrarTest::aSubPageWithANullKeyUsesTheMainPageKey).
        self::assertNull((new SubMenuPage('things', 'Things', 'Things Menu'))->capabilityKey);
    }

    #[Test]
    public function carriesItsOwnCapabilityKey(): void
    {
        $page = new SubMenuPage('things', 'Things', 'Things Menu', '/things', 'acme.things');

        self::assertSame('acme.things', $page->capabilityKey);
        self::assertSame('/things', $page->routeBase);
    }
}
