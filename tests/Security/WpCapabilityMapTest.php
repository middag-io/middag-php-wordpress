<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Security;

use InvalidArgumentException;
use Middag\WordPress\Security\CapabilityRegistrar;
use Middag\WordPress\Security\WpCapabilityMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-008 rule 8 and WP-006 row 10: the capability map is a bijection onto
 * the plugin's own capabilities, the ones its `CapabilityRegistrar` declares,
 * and never maps a key to a core or WooCommerce capability.
 *
 * @internal
 */
#[CoversClass(WpCapabilityMap::class)]
final class WpCapabilityMapTest extends TestCase
{
    #[Test]
    public function aMapIsABijectionOntoTheOwnCapabilities(): void
    {
        $registrar = new CapabilityRegistrar([
            'administrator' => ['acme_manage_quotes', 'acme_view_reports'],
            'shop_manager' => ['acme_manage_quotes'],
        ]);

        $map = new WpCapabilityMap(['quotes.manage' => 'acme_manage_quotes', 'reports.view' => 'acme_view_reports'], $registrar->declared());

        self::assertSame('acme_manage_quotes', $map->capabilityFor('quotes.manage'));
        self::assertNull($map->capabilityFor('unknown'));
    }

    /**
     * @return iterable<string, array{array<string, string>, list<string>, string}>
     */
    public static function drifts(): iterable
    {
        yield 'a value the registrar does not declare' => [['quotes.manage' => 'acme_manage_quotes', 'reports.view' => 'acme_view_reports'], ['acme_manage_quotes'], 'is not one the plugin registers'];

        yield 'a declared capability with no key' => [['quotes.manage' => 'acme_manage_quotes'], ['acme_manage_quotes', 'acme_view_reports'], 'has no key in the map'];
    }

    /**
     * @param array<string, string> $capabilities
     * @param list<string>          $own
     */
    #[Test]
    #[DataProvider('drifts')]
    public function theMapAndTheRegistrarCannotDrift(array $capabilities, array $own, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new WpCapabilityMap($capabilities, $own);
    }

    #[Test]
    public function aCoreCapabilityIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('maps to the core capability "manage_options"');

        new WpCapabilityMap(['settings.manage' => 'manage_options'], ['manage_options']);
    }

    #[Test]
    public function aWooCommerceCapabilityIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('maps to the core capability "manage_woocommerce"');

        new WpCapabilityMap(['shop.manage' => 'manage_woocommerce'], ['manage_woocommerce']);
    }

    #[Test]
    public function aDuplicateValueIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('map to the same capability "acme_manage_quotes"');

        new WpCapabilityMap(['quotes.manage' => 'acme_manage_quotes', 'quotes.edit' => 'acme_manage_quotes'], ['acme_manage_quotes']);
    }

    #[Test]
    public function anObjectScopedKeyMustBeAKeyOfTheMap(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not a key of the map');

        new WpCapabilityMap(['quotes.manage' => 'acme_manage_quotes'], ['acme_manage_quotes'], ['quotes.edit']);
    }
}
