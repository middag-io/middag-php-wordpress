<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Database;

use InvalidArgumentException;
use Middag\WordPress\Database\WpTableNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * @internal
 */
#[CoversClass(WpTableNames::class)]
final class WpTableNamesTest extends TestCase
{
    #[Test]
    public function buildsPhysicalNamesAndFollowsSwitchToBlog(): void
    {
        $wpdb = new wpdb();
        $names = new WpTableNames($wpdb, 'acme_');

        self::assertSame('wp_acme_orders', $names->physical('orders'));

        // switch_to_blog() changes $wpdb->prefix; the same instance follows it.
        $wpdb->prefix = 'wp_2_';
        self::assertSame('wp_2_acme_orders', $names->physical('orders'));

        $wpdb->prefix = 'wp_';
        self::assertSame('wp_acme_orders', $names->physical('orders'));
    }

    #[Test]
    public function aPhysicalNameIsReturnedUnchanged(): void
    {
        $names = new WpTableNames(new wpdb(), 'acme_');

        self::assertSame('wp_acme_orders', $names->physical('wp_acme_orders'));
        self::assertSame($names->physical('orders'), $names->physical($names->physical('orders')));
    }

    #[Test]
    public function anEmptyProductPrefixOnlyAddsTheSitePrefix(): void
    {
        self::assertSame('wp_orders', (new WpTableNames(new wpdb(), ''))->physical('orders'));
    }

    #[Test]
    #[DataProvider('badLogicalNames')]
    public function refusesALogicalNameThatIsNotABareIdentifier(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new WpTableNames(new wpdb(), 'acme_'))->physical($name);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badLogicalNames(): iterable
    {
        yield 'statement' => ['t; DROP'];

        yield 'empty' => [''];

        yield 'leading digit' => ['1orders'];

        yield 'dash' => ['my-orders'];

        yield 'backtick' => ['a`b'];

        yield 'space' => ['a b'];

        yield 'newline' => ["orders\n"];
    }

    #[Test]
    public function refusesAProductPrefixOutsideItsPattern(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new WpTableNames(new wpdb(), 'Acme-');
    }
}
