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

use Middag\WordPress\Admin\MenuPage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * WP-008, rule 10: the main page carries a domain capability key, with no
 * default.
 *
 * @internal
 */
#[CoversClass(MenuPage::class)]
final class MenuPageTest extends TestCase
{
    #[Test]
    public function carriesACapabilityKey(): void
    {
        $page = new MenuPage('Acme', 'Acme Menu', 'acme.manage');

        self::assertSame('Acme', $page->pageTitle);
        self::assertSame('Acme Menu', $page->menuTitle);
        self::assertSame('acme.manage', $page->capabilityKey);
        self::assertSame('', $page->icon);
        self::assertNull($page->position);
        self::assertSame('/', $page->routeBase);
    }

    #[Test]
    public function theCapabilityKeyHasNoDefault(): void
    {
        $parameter = (new ReflectionMethod(MenuPage::class, '__construct'))->getParameters()[2];

        self::assertSame('capabilityKey', $parameter->getName());
        self::assertFalse($parameter->isOptional());
        self::assertSame('string', (string) $parameter->getType());
    }

    #[Test]
    public function constructorExposesIconPositionAndRouteBaseWhenProvided(): void
    {
        $page = new MenuPage(
            'Acme',
            'Acme Menu',
            'acme.manage',
            icon: 'dashicons-admin-generic',
            position: 26,
            routeBase: '/dashboard',
        );

        self::assertSame('dashicons-admin-generic', $page->icon);
        self::assertSame(26, $page->position);
        self::assertSame('/dashboard', $page->routeBase);
    }
}
