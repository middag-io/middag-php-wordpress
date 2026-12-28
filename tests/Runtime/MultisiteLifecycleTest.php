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

use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\WordPress\Http\Session\WpSessionGarbageCollector;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Runtime\WpSiteActivationNotice;
use Middag\WordPress\Tests\Database\Schema\FakeSchemaWpdb;
use Middag\WordPress\Tests\Runtime\Fixture\FixturePluginKernel;
use Middag\WordPress\Tests\Runtime\Fixture\LifecycleKernel;
use Middag\WordPress\Tests\Runtime\Fixture\RecordingUninstall;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/**
 * WP-011, "Multisite", on the multisite stubs (each site keeps its own
 * options): a network activation and a network deactivation run on every
 * site, a site activation and deactivation on the current one, the uninstall
 * boots the entry once and cleans every site, a site created on the network
 * while the plugin is active there is activated, and a deleted site loses
 * the adapter's state and the plugin's tables.
 *
 * The same rules on a real multisite: Integration\Multisite\NetworkLifecycleTest.
 *
 * @internal
 */
final class MultisiteLifecycleTest extends DumpTestCase
{
    private const array STUBS = [
        '__wp_test_cron', '__wp_test_scheduled_events', '__wp_test_recurring_events', '__wp_test_next_scheduled',
        '__wp_test_cleared_hooks', '__wp_test_actions', '__wp_test_filters', '__wp_test_switches',
        '__wp_test_get_sites_args', '__wp_test_site_options', '__wp_test_blog_stack', '__wp_test_dbdelta',
        '__wp_test_transients', '__wp_test_transient_expiry', '__wp_test_transient_deadline',
    ];

    protected function setUp(): void
    {
        foreach (self::STUBS as $stub) {
            $GLOBALS[$stub] = [];
        }

        parent::setUp();
        LifecycleKernel::reset();
        RecordingUninstall::$runs = 0;
        $GLOBALS['__wp_test_multisite'] = true;
        $GLOBALS['__wp_test_sites'] = [1, 2, 3];
        $GLOBALS['__wp_test_blog_id'] = 1;
        $GLOBALS['__wp_test_network_options'] = [];
        $GLOBALS['__wp_test_options'] = [];
        $GLOBALS['__wp_test_did_action'] = ['plugins_loaded' => 1];
        $GLOBALS['wpdb'] = new FakeSchemaWpdb();

        require_once __DIR__ . '/../stubs/wp-schema-stubs.php';
    }

    protected function tearDown(): void
    {
        LifecycleKernel::reset();
        RecordingUninstall::$runs = 0;

        foreach ([...self::STUBS, '__wp_test_is_admin', '__wp_test_multisite', '__wp_test_sites', '__wp_test_blog_id', '__wp_test_network_options', '__wp_test_options', '__wp_test_did_action', 'wpdb'] as $stub) {
            unset($GLOBALS[$stub]);
        }

        parent::tearDown();
    }

    #[Test]
    public function aNetworkActivationActivatesEverySite(): void
    {
        LifecycleKernel::$schemaVersion = 1;

        LifecycleKernel::activate(true);

        self::assertSame(['activate@1', 'activate@2', 'activate@3'], LifecycleKernel::$sites);
        self::assertSame([['fields' => 'ids', 'number' => 0, 'network_id' => 1]], $GLOBALS['__wp_test_get_sites_args'], 'every site of this network, past the default page of 100');

        foreach ([1, 2, 3] as $site) {
            self::assertSame(1, $this->siteOption($site, 'lifecycle_schema_version'), 'the schema is installed on site ' . $site);
        }

        self::assertSame(1, get_current_blog_id(), 'the activation switches back');
    }

    #[Test]
    public function anActivationBehindRunsThePluginsUpgradeStepWithTheVersionsAndAConnection(): void
    {
        $GLOBALS['__wp_test_multisite'] = false;
        LifecycleKernel::$schemaVersion = 2;
        $GLOBALS['__wp_test_options'] = ['lifecycle_schema_version' => 1];

        LifecycleKernel::activate();

        self::assertContains('beforeSchemaUpgrade 1>2 wp_lifecycle_notes', LifecycleKernel::$calls);
        self::assertLessThan(array_search('activate', LifecycleKernel::$calls, true), array_search('beforeSchemaUpgrade 1>2 wp_lifecycle_notes', LifecycleKernel::$calls, true));
        self::assertSame(2, $GLOBALS['__wp_test_options']['lifecycle_schema_version']);
    }

    #[Test]
    public function aSiteActivationOnANetworkActivatesTheCurrentSiteOnly(): void
    {
        LifecycleKernel::activate(false);

        self::assertSame(['activate@1'], LifecycleKernel::$sites);
        self::assertSame([], $GLOBALS['__wp_test_switches']);
        self::assertSame([], $GLOBALS['__wp_test_get_sites_args']);
    }

    #[Test]
    public function aNetworkDeactivationDeactivatesEverySite(): void
    {
        foreach ([1, 2, 3] as $site) {
            $GLOBALS['__wp_test_site_options'][$site] = ['lifecycle_rewrite_fingerprint' => 'abc'];
        }
        $GLOBALS['__wp_test_options'] = $GLOBALS['__wp_test_site_options'][1];

        LifecycleKernel::deactivate(true);

        self::assertSame(['deactivate@1', 'deactivate@2', 'deactivate@3'], LifecycleKernel::$sites);
        self::assertSame([['fields' => 'ids', 'number' => 0, 'network_id' => 1]], $GLOBALS['__wp_test_get_sites_args'], "another network's sites are not deactivated");

        foreach ([1, 2, 3] as $site) {
            self::assertNull($this->siteOption($site, 'lifecycle_rewrite_fingerprint'), 'site ' . $site . ' is deactivated');
        }

        self::assertCount(3, array_keys($GLOBALS['__wp_test_cleared_hooks'], WpSessionGarbageCollector::hookFor('lifecycle'), true), 'the sweep is cleared on each site');
    }

    #[Test]
    public function aNetworkDeactivationKeepsASiteThatActivatedThePluginByItself(): void
    {
        $GLOBALS['__wp_test_site_options'][2] = ['active_plugins' => [plugin_basename(FixturePluginKernel::PLUGIN_FILE)], 'lifecycle_rewrite_fingerprint' => 'abc'];

        LifecycleKernel::deactivate(true);

        self::assertSame(['deactivate@1', 'deactivate@3'], LifecycleKernel::$sites);
        self::assertSame('abc', $this->siteOption(2, 'lifecycle_rewrite_fingerprint'), 'site 2 keeps its state');
    }

    #[Test]
    public function aStepThatThrowsStillSwitchesBack(): void
    {
        LifecycleKernel::$throwOnSite = 2;

        try {
            LifecycleKernel::activate(true);
            self::fail('The exception of the step reaches the caller.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        self::assertSame(['activate@1', 'activate@2'], LifecycleKernel::$sites, 'the sites before it are done, the rest not');
        self::assertSame(1, get_current_blog_id(), 'switched back to the original site');
        self::assertSame([], $GLOBALS['__wp_test_blog_stack'], 'no switch left open');
    }

    #[Test]
    public function aSiteDeactivationOnANetworkDeactivatesTheCurrentSiteOnly(): void
    {
        LifecycleKernel::deactivate();

        self::assertSame(['deactivate@1'], LifecycleKernel::$sites);
        self::assertSame([], $GLOBALS['__wp_test_switches']);
    }

    #[Test]
    public function theUninstallBootsTheEntryOnceAndCleansEverySite(): void
    {
        LifecycleKernel::$withEntry = true;

        foreach ([1, 2, 3] as $site) {
            $GLOBALS['__wp_test_site_options'][$site] = ['lifecycle_rewrite_fingerprint' => 'abc'];
        }
        $GLOBALS['__wp_test_options'] = $GLOBALS['__wp_test_site_options'][1];

        LifecycleKernel::uninstall();

        self::assertSame(1, RecordingUninstall::$runs, 'the entry runs once');
        self::assertSame(['entry@1', 'uninstall@1', 'uninstall@2', 'uninstall@3'], LifecycleKernel::$sites, 'the entry first, then onUninstall() on each site');
        self::assertSame([['fields' => 'ids', 'number' => 0]], $GLOBALS['__wp_test_get_sites_args'], "every network: the plugin's files are shared");

        foreach ([1, 2, 3] as $site) {
            self::assertNull($this->siteOption($site, 'lifecycle_rewrite_fingerprint'), 'site ' . $site . ' is cleaned');
        }
    }

    #[Test]
    public function aSiteWhoseUninstallThrowsIsLoggedAndTheNextOnesAreCleaned(): void
    {
        LifecycleKernel::$throwOnUninstallOfSite = 2;

        LifecycleKernel::uninstall();

        self::assertSame(['uninstall@1', 'uninstall@2', 'uninstall@3'], LifecycleKernel::$sites);
        self::assertSame(1, get_current_blog_id(), 'switched back');
        self::assertStringContainsString('site 2', $this->log());
        self::assertStringContainsString('The uninstall failed on this site.', $this->log());
        self::assertSame(array_fill(0, 3, WpSessionGarbageCollector::hookFor('lifecycle')), $GLOBALS['__wp_test_cleared_hooks'], 'the sweep goes on every site');
    }

    #[Test]
    public function theFailureOfTheUninstallOfASingleSiteReachesWordPress(): void
    {
        $GLOBALS['__wp_test_multisite'] = false;
        LifecycleKernel::$throwOnUninstallOfSite = 1;

        try {
            LifecycleKernel::uninstall();
            self::fail('The failure is not hidden.');
        } catch (RuntimeException $exception) {
            self::assertSame('The uninstall failed on this site.', $exception->getMessage());
        }

        self::assertSame([WpSessionGarbageCollector::hookFor('lifecycle')], $GLOBALS['__wp_test_cleared_hooks']);
    }

    #[Test]
    public function theUninstallOfASingleSiteRunsOnce(): void
    {
        $GLOBALS['__wp_test_multisite'] = false;

        LifecycleKernel::uninstall();

        self::assertSame(['uninstall@1'], LifecycleKernel::$sites);
        self::assertSame([], $GLOBALS['__wp_test_switches']);
    }

    #[Test]
    public function aSiteCreatedOnTheNetworkIsActivatedWhenThePluginIsActiveThere(): void
    {
        LifecycleKernel::$schemaVersion = 1;
        $GLOBALS['__wp_test_network_options']['active_sitewide_plugins'] = [plugin_basename(FixturePluginKernel::PLUGIN_FILE) => time()];
        LifecycleKernel::init();

        do_action('wp_initialize_site', (object) ['blog_id' => 7]);

        self::assertContains('activate@7', LifecycleKernel::$sites);
        self::assertSame(1, $this->siteOption(7, 'lifecycle_schema_version'), 'the new site gets the schema');
        self::assertSame(100, $this->priority('wp_initialize_site'), "after WordPress created the site's tables");
    }

    #[Test]
    public function aSiteCreatedWhoseActivationThrowsIsLoggedAndShownToTheNetworkAdminNotThrown(): void
    {
        LifecycleKernel::$schemaVersion = 1;
        LifecycleKernel::$throwOnSite = 7;
        $GLOBALS['__wp_test_network_options']['active_sitewide_plugins'] = [plugin_basename(FixturePluginKernel::PLUGIN_FILE) => time()];
        LifecycleKernel::init();

        // WordPress has created the site: an exception here would end wp_insert_site().
        do_action('wp_initialize_site', (object) ['blog_id' => 7]);

        self::assertSame(1, get_current_blog_id(), 'switched back');
        self::assertContains('activate@7', LifecycleKernel::$sites);
        self::assertStringContainsString('site 7', $this->log());
        self::assertStringContainsString(RuntimeException::class, $this->log());
        self::assertSame([7], $GLOBALS['__wp_test_network_options']['lifecycle_site_activation_failures'] ?? null);

        $GLOBALS['__wp_test_caps'] = ['manage_network_plugins' => true];
        ob_start();
        do_action('network_admin_notices');
        $notice = (string) ob_get_clean();
        unset($GLOBALS['__wp_test_caps']);

        self::assertStringContainsString('lifecycle', $notice);
        self::assertStringContainsString('7', $notice);
        self::assertStringNotContainsString('RuntimeException', $notice, 'the exception stays in the log');
    }

    /**
     * The repair path: the next admin request to a site whose activation
     * failed runs the activation of that site again, before the boot, and a
     * completed one takes the site off the list.
     */
    #[Test]
    public function theNextAdminRequestToAFailedSiteRunsItsActivationAgain(): void
    {
        LifecycleKernel::$schemaVersion = 1;
        LifecycleKernel::$throwOnSite = 7;
        $GLOBALS['__wp_test_sites'] = [1, 7];
        $GLOBALS['__wp_test_network_options']['active_sitewide_plugins'] = [plugin_basename(FixturePluginKernel::PLUGIN_FILE) => time()];
        LifecycleKernel::init();
        do_action('wp_initialize_site', (object) ['blog_id' => 7]);
        self::assertSame([7], $GLOBALS['__wp_test_network_options']['lifecycle_site_activation_failures'] ?? null);

        // The cause is fixed; a request to the site's admin follows.
        LifecycleKernel::$throwOnSite = 0;
        LifecycleKernel::$sites = [];
        WpKernel::resetAll();
        $GLOBALS['__wp_test_blog_id'] = 7;
        $GLOBALS['__wp_test_is_admin'] = true;

        LifecycleKernel::init();

        self::assertSame(['activate@7'], LifecycleKernel::$sites);
        self::assertSame([], $GLOBALS['__wp_test_network_options']['lifecycle_site_activation_failures'] ?? [], 'the repaired site leaves the list');
        self::assertArrayNotHasKey('lifecycle_site_activation_retry', $GLOBALS['__wp_test_options'], 'a completed repair forgets its last try');

        // Nothing is listed any more: the next admin request runs nothing.
        WpKernel::resetAll();
        LifecycleKernel::$sites = [];
        LifecycleKernel::init();
        self::assertSame([], LifecycleKernel::$sites);
    }

    /**
     * A repair that throws again is logged, keeps the site listed, and waits
     * the retry interval before the next try.
     */
    #[Test]
    public function aRepairThatFailsAgainWaitsBeforeTheNextTry(): void
    {
        LifecycleKernel::$throwOnSite = 7;
        $GLOBALS['__wp_test_network_options']['active_sitewide_plugins'] = [plugin_basename(FixturePluginKernel::PLUGIN_FILE) => time()];
        $GLOBALS['__wp_test_network_options']['lifecycle_site_activation_failures'] = [7];
        $GLOBALS['__wp_test_blog_id'] = 7;
        $GLOBALS['__wp_test_is_admin'] = true;

        LifecycleKernel::init();

        self::assertSame(['activate@7'], LifecycleKernel::$sites);
        self::assertStringContainsString('could not repair the activation of the site 7', $this->log());
        self::assertSame([7], $GLOBALS['__wp_test_network_options']['lifecycle_site_activation_failures']);
        self::assertEqualsWithDelta(time(), (int) ($GLOBALS['__wp_test_options']['lifecycle_site_activation_retry'] ?? 0), 2, 'the claim holds the time of the try');

        WpKernel::resetAll();
        LifecycleKernel::$sites = [];
        LifecycleKernel::init();
        self::assertSame([], LifecycleKernel::$sites, 'within the interval nothing runs');

        // Once the interval has passed, the next admin request tries again.
        $GLOBALS['__wp_test_options']['lifecycle_site_activation_retry'] = (string) (time() - WpSiteActivationNotice::RETRY_INTERVAL);
        LifecycleKernel::$throwOnSite = 0;
        WpKernel::resetAll();
        LifecycleKernel::init();
        self::assertSame(['activate@7'], LifecycleKernel::$sites);
        self::assertSame([], $GLOBALS['__wp_test_network_options']['lifecycle_site_activation_failures'] ?? []);
    }

    /**
     * No repair runs on a front request, on another site, or when the plugin
     * is not active on the network.
     */
    #[Test]
    public function aRepairRunsOnlyOnAnAdminRequestToTheListedSiteOfANetworkActivePlugin(): void
    {
        $GLOBALS['__wp_test_network_options']['lifecycle_site_activation_failures'] = [7];
        $GLOBALS['__wp_test_blog_id'] = 7;

        // The front of the site.
        $GLOBALS['__wp_test_network_options']['active_sitewide_plugins'] = [plugin_basename(FixturePluginKernel::PLUGIN_FILE) => time()];
        LifecycleKernel::init();
        self::assertSame([], LifecycleKernel::$sites, 'a front request');

        // The admin of another site.
        WpKernel::resetAll();
        $GLOBALS['__wp_test_is_admin'] = true;
        $GLOBALS['__wp_test_blog_id'] = 2;
        LifecycleKernel::init();
        self::assertSame([], LifecycleKernel::$sites, 'another site');

        // The plugin is no longer active on the network.
        WpKernel::resetAll();
        $GLOBALS['__wp_test_blog_id'] = 7;
        $GLOBALS['__wp_test_network_options']['active_sitewide_plugins'] = [];
        LifecycleKernel::init();
        self::assertSame([], LifecycleKernel::$sites, 'not network-active');
        self::assertSame([7], $GLOBALS['__wp_test_network_options']['lifecycle_site_activation_failures']);
    }

    #[Test]
    public function theNoticeOfAFailedSiteIsHiddenFromOtherUsersAndClearedByTheNextActivation(): void
    {
        LifecycleKernel::$schemaVersion = 1;
        LifecycleKernel::$throwOnSite = 7;
        $GLOBALS['__wp_test_sites'] = [1, 7];
        $GLOBALS['__wp_test_network_options']['active_sitewide_plugins'] = [plugin_basename(FixturePluginKernel::PLUGIN_FILE) => time()];
        LifecycleKernel::init();
        do_action('wp_initialize_site', (object) ['blog_id' => 7]);

        ob_start();
        do_action('network_admin_notices');
        self::assertSame('', (string) ob_get_clean(), 'only a user who manages network plugins sees it');

        LifecycleKernel::$throwOnSite = 0;
        LifecycleKernel::activate(true);

        self::assertSame([], $GLOBALS['__wp_test_network_options']['lifecycle_site_activation_failures'] ?? []);
    }

    #[Test]
    public function aDeletedSiteDropsItsActivationFailure(): void
    {
        $GLOBALS['__wp_test_network_options']['lifecycle_site_activation_failures'] = [7, 9];
        LifecycleKernel::init();

        do_action('wp_uninitialize_site', (object) ['blog_id' => 7]);

        self::assertSame([9], $GLOBALS['__wp_test_network_options']['lifecycle_site_activation_failures']);
    }

    #[Test]
    public function aSiteCreatedOnTheNetworkIsLeftAloneWhenThePluginIsActivePerSite(): void
    {
        LifecycleKernel::init();

        do_action('wp_initialize_site', (object) ['blog_id' => 7]);

        self::assertSame([], LifecycleKernel::$sites);
    }

    #[Test]
    public function aDeletedSiteLosesTheAdaptersStateAndThePluginsTables(): void
    {
        LifecycleKernel::$schemaVersion = 1;
        $GLOBALS['__wp_test_site_options'][2] = ['lifecycle_rewrite_fingerprint' => 'abc'];
        LifecycleKernel::init();

        do_action('wp_uninitialize_site', (object) ['blog_id' => 2]);

        self::assertNull($this->siteOption(2, 'lifecycle_rewrite_fingerprint'));
        self::assertSame(5, $this->priority('wp_uninitialize_site'), 'before WordPress drops the tables');
        self::assertSame(1, get_current_blog_id());

        // The filter runs while WordPress is switched to the deleted site.
        switch_to_blog(2);
        $tables = ['wp_2_posts'];
        foreach ($GLOBALS['__wp_test_filters']['wpmu_drop_tables'] ?? [] as $filter) {
            $tables = ($filter['callback'])($tables, 2);
        }
        restore_current_blog();

        self::assertSame(['wp_2_posts', 'wp_2_lifecycle_widgets'], $tables);
    }

    #[Test]
    public function aReinstallWhoseSchemaVersionSurvivedGetsTheFailureTableBack(): void
    {
        // The uninstall dropped the failure table and kept the version.
        LifecycleKernel::$schemaVersion = 1;
        LifecycleKernel::$withFailureTable = true;
        $GLOBALS['__wp_test_multisite'] = false;
        $GLOBALS['__wp_test_options'] = ['lifecycle_schema_version' => 1];
        $GLOBALS['wpdb']->tables['wp_lifecycle_messenger_failures'] = ['columns' => ['id'], 'indexes' => []];

        LifecycleKernel::activate();

        $statements = implode("\n", array_map(static fn (array $call): string => \is_array($call['sql']) ? implode("\n", $call['sql']) : (string) $call['sql'], $GLOBALS['__wp_test_dbdelta']));
        self::assertStringContainsString('lifecycle_messenger_failures', $statements);
    }

    #[Test]
    public function anActivationWhoseFailureTableIsNotCreatedSaysSoAndKeepsTheVersion(): void
    {
        LifecycleKernel::$schemaVersion = 1;
        LifecycleKernel::$withFailureTable = true;
        $GLOBALS['__wp_test_multisite'] = false;

        try {
            LifecycleKernel::activate();
            self::fail('dbDelta() reports no failure, so the activation has to.');
        } catch (MiddagPersistenceException $exception) {
            self::assertStringContainsString('wp_lifecycle_messenger_failures was not created', $exception->getMessage());
        }

        self::assertArrayNotHasKey('lifecycle_schema_version', $GLOBALS['__wp_test_options'], 'the next request tries again');
    }

    #[Test]
    public function anActivationThatThrowsLeavesNoEventAndTheNextOneCompletes(): void
    {
        $GLOBALS['__wp_test_multisite'] = false;
        LifecycleKernel::$schemaVersion = 1;
        LifecycleKernel::$throwOnSite = 1;
        $sweep = WpSessionGarbageCollector::hookFor('lifecycle');

        try {
            LifecycleKernel::activate();
            self::fail("The plugin's exception reaches WordPress, which leaves the plugin inactive.");
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        self::assertSame(1, $this->siteOption(1, 'lifecycle_schema_version'), 'the schema step ran before');
        self::assertSame([], array_values(array_filter($GLOBALS['__wp_test_recurring_events'], static fn (array $event): bool => ($event['hook'] ?? null) === $sweep)), 'nothing is scheduled');

        LifecycleKernel::$throwOnSite = 0;
        LifecycleKernel::activate();

        self::assertSame(['activate@1', 'activate@1'], LifecycleKernel::$sites);
        self::assertCount(1, array_filter($GLOBALS['__wp_test_recurring_events'], static fn (array $event): bool => ($event['hook'] ?? null) === $sweep), 'the sweep, once');
    }

    #[Test]
    public function aNetworkActivationThatThrowsOnOneSiteSchedulesNothingAnywhere(): void
    {
        LifecycleKernel::$throwOnSite = 2;
        // Site 1 is the current site: its options are the current store.
        $GLOBALS['__wp_test_options'] = ['lifecycle_messenger_parked' => ['parked']];

        try {
            LifecycleKernel::activate(true);
            self::fail('The exception of site 2 reaches WordPress.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        self::assertSame(['activate@1', 'activate@2'], LifecycleKernel::$sites);
        self::assertSame([], $GLOBALS['__wp_test_recurring_events'], 'no sweep on site 1 either');
        self::assertSame(['parked'], $this->siteOption(1, 'lifecycle_messenger_parked'), "site 1's parked messages stay parked");
    }

    #[Test]
    public function aSingleSiteRegistersNoNetworkHook(): void
    {
        $GLOBALS['__wp_test_multisite'] = false;

        LifecycleKernel::init();

        foreach (['wp_initialize_site', 'wp_uninitialize_site'] as $hook) {
            self::assertArrayNotHasKey($hook, $GLOBALS['__wp_test_actions']);
        }

        self::assertArrayNotHasKey('wpmu_drop_tables', $GLOBALS['__wp_test_filters']);
    }

    private function siteOption(int $site, string $name): mixed
    {
        $store = $site === get_current_blog_id() ? ($GLOBALS['__wp_test_options'] ?? []) : ($GLOBALS['__wp_test_site_options'][$site] ?? []);

        return $store[$name] ?? null;
    }

    private function priority(string $hook): ?int
    {
        return $GLOBALS['__wp_test_actions'][$hook][0]['priority'] ?? null;
    }
}
