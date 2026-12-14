<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use Middag\WordPress\Runtime\WpSiteActivationNotice;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * The claim of a site's activation repair is one row of the options table,
 * written with `INSERT IGNORE`: the database, not a read of a transient or
 * an option cache, decides which request runs the repair.
 *
 * @internal
 */
#[CoversClass(WpSiteActivationNotice::class)]
final class WpSiteActivationRetryClaimTest extends TestCase
{
    private const string CLAIM = 'claimit_site_activation_retry';

    protected function setUp(): void
    {
        $GLOBALS['__wp_test_options'] = [];
        $GLOBALS['__wp_test_transients'] = [];
        $GLOBALS['wpdb'] = new wpdb();
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_transients'], $GLOBALS['wpdb']);
    }

    #[Test]
    public function twoClaimsInARowGiveTheRepairToTheFirstOnly(): void
    {
        $first = new WpSiteActivationNotice('claimit');
        $second = new WpSiteActivationNotice('claimit');

        self::assertTrue($first->claimRetry());
        $held = $GLOBALS['__wp_test_options'][self::CLAIM];

        self::assertFalse($second->claimRetry());
        self::assertSame($held, $GLOBALS['__wp_test_options'][self::CLAIM], 'the second claim changed nothing');
        self::assertSame([], $GLOBALS['__wp_test_transients'], 'no transient takes part in the claim');
    }

    /**
     * A transient or cached read that says "free" does not matter: the row
     * is in the table, so the insert of the second request is ignored.
     */
    #[Test]
    public function aStaleReadOfTheClaimDoesNotLetASecondRequestIn(): void
    {
        $notice = new WpSiteActivationNotice('claimit');

        self::assertTrue($notice->claimRetry());

        unset($GLOBALS['__wp_test_transients']['claimit_site_activation_retry']);
        wp_cache_delete(self::CLAIM, 'options');

        self::assertFalse($notice->claimRetry());
    }

    #[Test]
    public function aClaimOlderThanTheIntervalIsTakenOverByOneRequest(): void
    {
        $stale = (string) (time() - WpSiteActivationNotice::RETRY_INTERVAL);
        $GLOBALS['__wp_test_options'][self::CLAIM] = $stale;

        self::assertTrue((new WpSiteActivationNotice('claimit'))->claimRetry());
        self::assertNotSame($stale, $GLOBALS['__wp_test_options'][self::CLAIM]);
        self::assertFalse((new WpSiteActivationNotice('claimit'))->claimRetry(), 'the taken-over claim is fresh');
    }

    /**
     * Two requests read the same stale claim; the one whose delete removes
     * that exact row takes it over, the other one finds it gone.
     */
    #[Test]
    public function aStaleClaimAlreadyTakenOverIsNotTakenAgain(): void
    {
        $GLOBALS['__wp_test_options'][self::CLAIM] = (string) (time() - WpSiteActivationNotice::RETRY_INTERVAL);
        $wpdb = $GLOBALS['wpdb'];
        self::assertInstanceOf(wpdb::class, $wpdb);

        // The other request took the stale claim over between this request's
        // read and its delete: the delete matches no row.
        $taken = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s", self::CLAIM));
        self::assertTrue((new WpSiteActivationNotice('claimit'))->claimRetry());
        self::assertSame(0, $wpdb->delete($wpdb->options, ['option_name' => self::CLAIM, 'option_value' => $taken]));
    }

    #[Test]
    public function aReleasedClaimCanBeTakenAgain(): void
    {
        $notice = new WpSiteActivationNotice('claimit');

        self::assertTrue($notice->claimRetry());
        $notice->releaseRetry();

        self::assertArrayNotHasKey(self::CLAIM, $GLOBALS['__wp_test_options']);
        self::assertTrue($notice->claimRetry());
    }

    #[Test]
    public function noClaimIsGivenWithoutADatabase(): void
    {
        unset($GLOBALS['wpdb']);

        self::assertFalse((new WpSiteActivationNotice('claimit'))->claimRetry());
    }
}
