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
    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_doing_it_wrong']);
        parent::tearDown();
    }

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
    public function aPhysicalNameIsPrefixedAgain(): void
    {
        $names = new WpTableNames(new wpdb(), 'acme_');

        self::assertSame('wp_acme_wp_acme_orders', $names->physical('wp_acme_orders'), 'logical names only');
    }

    #[Test]
    public function aNameThatStartsWithTheFullPrefixIsReportedOncePerName(): void
    {
        unset($GLOBALS['__wp_test_doing_it_wrong']);
        $names = new WpTableNames(new wpdb(), 'acme_');

        $names->physical('wp_acme_orders');
        $names->physical('wp_acme_orders');
        $names->physical('orders');

        $reports = $GLOBALS['__wp_test_doing_it_wrong'] ?? [];
        self::assertCount(1, $reports, 'once per name, and never for a logical name');
        self::assertSame(WpTableNames::class . '::physical', $reports[0][0]);
        self::assertStringContainsString('"wp_acme_orders" already starts with the table prefix "wp_acme_"', $reports[0][1]);
        self::assertStringContainsString('names the table "wp_acme_wp_acme_orders"', $reports[0][1]);
        self::assertStringContainsString('Pass the logical name "orders"', $reports[0][1]);

        $names->physical('wp_acme_items');
        self::assertCount(2, $GLOBALS['__wp_test_doing_it_wrong'], 'another name is reported too');
    }

    #[Test]
    public function aNameThatStartsWithTheNetworksBasePrefixIsReportedOnAnotherSite(): void
    {
        unset($GLOBALS['__wp_test_doing_it_wrong']);
        $wpdb = new wpdb();
        $wpdb->prefix = 'wp_2_';
        $wpdb->base_prefix = 'wp_';

        self::assertSame('wp_2_acme_wp_acme_orders', (new WpTableNames($wpdb, 'acme_'))->physical('wp_acme_orders'));
        self::assertCount(1, $GLOBALS['__wp_test_doing_it_wrong'] ?? []);
        self::assertStringContainsString('table prefix "wp_acme_"', $GLOBALS['__wp_test_doing_it_wrong'][0][1]);
    }

    /**
     * A name is checked once per site prefix: after switch_to_blog() the
     * same name is checked against the new prefix.
     */
    #[Test]
    public function aNameIsCheckedAgainAfterTheSitePrefixChanged(): void
    {
        unset($GLOBALS['__wp_test_doing_it_wrong']);
        $wpdb = new wpdb();
        $names = new WpTableNames($wpdb, 'acme_');

        $names->physical('wp_2_acme_orders');
        $names->physical('wp_2_acme_orders');
        self::assertArrayNotHasKey('__wp_test_doing_it_wrong', $GLOBALS, 'a logical name on the main site');

        $wpdb->prefix = 'wp_2_';
        $names->physical('wp_2_acme_orders');
        $names->physical('wp_2_acme_orders');
        self::assertCount(1, $GLOBALS['__wp_test_doing_it_wrong'] ?? [], 'a doubled name on site 2, reported once');
    }

    /**
     * With an empty plugin prefix a logical name may begin with the site
     * prefix, so nothing is reported; nor is a name that is only the prefix
     * of a logical one or that merely begins with the plugin prefix.
     */
    #[Test]
    public function aNameThatCannotBeToldApartFromALogicalOneIsNotReported(): void
    {
        unset($GLOBALS['__wp_test_doing_it_wrong']);
        $wpdb = new wpdb();

        (new WpTableNames($wpdb, ''))->physical('wp_orders');
        (new WpTableNames($wpdb, 'acme_'))->physical('acme_orders');
        (new WpTableNames($wpdb, 'acme_'))->physical('wp_acmeorders');

        self::assertArrayNotHasKey('__wp_test_doing_it_wrong', $GLOBALS);
    }

    /**
     * A logical name that begins with the site prefix is still a logical
     * name: `middag_event_delivery` on a site whose prefix is `m`, `mid` or
     * `middag_` gets the prefix like any other.
     */
    #[Test]
    #[DataProvider('sitePrefixes')]
    public function aLogicalNameThatBeginsWithTheSitePrefixIsPrefixed(string $sitePrefix): void
    {
        $wpdb = new wpdb();
        $wpdb->prefix = $sitePrefix;

        self::assertSame($sitePrefix . 'middag_event_delivery', (new WpTableNames($wpdb, ''))->physical('middag_event_delivery'));
        self::assertSame($sitePrefix . 'acme_middag_event_delivery', (new WpTableNames($wpdb, 'acme_'))->physical('middag_event_delivery'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sitePrefixes(): iterable
    {
        foreach (['wp_', 'm', 'mid', 'middag_'] as $prefix) {
            yield $prefix => [$prefix];
        }
    }

    #[Test]
    public function anEmptyPluginPrefixOnlyAddsTheSitePrefix(): void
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
    public function thePhysicalNameMayBeExactly64CharactersButNotMore(): void
    {
        $names = new WpTableNames(new wpdb(), 'acme_');
        $fits = str_repeat('a', 64 - \strlen('wp_acme_'));

        self::assertSame(64, \strlen($names->physical($fits)));

        $this->expectException(InvalidArgumentException::class);

        $names->physical($fits . 'a');
    }

    #[Test]
    public function aHugeHostileNameIsNotEchoedWhole(): void
    {
        $names = new WpTableNames(new wpdb(), 'acme_');
        $huge = str_repeat('a', 5000) . ';DROP';

        try {
            $names->physical($huge);
            self::fail('The name must be refused.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            self::assertLessThan(200, \strlen($invalidArgumentException->getMessage()));
            self::assertStringContainsString(str_repeat('a', 64) . '…', $invalidArgumentException->getMessage());
            self::assertStringNotContainsString(str_repeat('a', 65), $invalidArgumentException->getMessage());
        }
    }

    #[Test]
    public function refusesAPluginPrefixOutsideItsPattern(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new WpTableNames(new wpdb(), 'Acme-');
    }
}
