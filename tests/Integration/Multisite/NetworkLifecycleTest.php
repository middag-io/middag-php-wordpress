<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Multisite;

use Closure;
use DomainException;
use Middag\WordPress\Bus\WpRecurringTurnStore;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpNamedLock;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Exception\WordPressDatabaseException;
use Middag\WordPress\Http\Session\WpSessionGarbageCollector;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Runtime\WpSiteActivationNotice;
use Middag\WordPress\Tests\Integration\EndsAConnection;
use Middag\WordPress\Tests\Integration\Multisite\Fixture\NetworkKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WP_Screen;
use WP_Site;
use wpdb;

/**
 * WP-011, "Multisite", on a real WordPress network: a network activation
 * installs the plugin's tables and its session sweep on every site, a site
 * created later while the plugin is active on the network gets them too, a
 * network deactivation clears the sweep everywhere, the uninstall cleans
 * every site, and a deleted site takes the plugin's tables with it.
 *
 * Each test builds its own sites and removes them.
 *
 * @internal
 */
final class NetworkLifecycleTest extends TestCase
{
    use EndsAConnection;

    /** @var list<int> */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();
        NetworkKernel::$sites = [];
        WpKernel::resetAll();
    }

    protected function tearDown(): void
    {
        NetworkKernel::$throw = false;
        NetworkKernel::$throwOnSite = 0;
        NetworkKernel::$dropTables = false;
        foreach ($this->created as $siteId) {
            if (get_site($siteId) instanceof WP_Site) {
                wp_delete_site($siteId);
            }
        }

        NetworkKernel::uninstall();
        delete_site_option('active_sitewide_plugins');
        delete_site_option(NetworkKernel::COMPONENT . '_site_activation_failures');
        $this->removeHooks();
        WpKernel::resetAll();
        NetworkKernel::$sites = [];
        parent::tearDown();
    }

    #[Test]
    public function aNetworkActivationInstallsEverySite(): void
    {
        $two = $this->site('two');
        $three = $this->site('three');

        NetworkKernel::activate(true);

        foreach ([1, $two, $three] as $siteId) {
            self::assertTrue($this->tableExists($siteId, 'netk_notes'), 'the schema table on site ' . $siteId);
            self::assertTrue($this->tableExists($siteId, 'netk_messenger_failures'), 'the failure table on site ' . $siteId);
            self::assertNotFalse($this->onSite($siteId, static fn (): false|int => wp_next_scheduled(WpSessionGarbageCollector::hookFor(NetworkKernel::COMPONENT))), 'the session sweep on site ' . $siteId);
        }

        self::assertSame(['activate@1', 'activate@' . $two, 'activate@' . $three], NetworkKernel::$sites);
        self::assertSame(1, get_current_blog_id());
    }

    #[Test]
    public function eachSiteHasItsOwnTurnOfAQueuedCommandAndItsOwnLockOfAMessage(): void
    {
        $two = $this->site('turns');
        NetworkKernel::activate(true);
        $store = new WpRecurringTurnStore(NetworkKernel::COMPONENT);
        $process = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        // In a network a connection names its tables only when it knows the site.
        $process->options = $GLOBALS['wpdb']->options;

        self::assertTrue($store->swap('same', null, 'one'));
        self::assertTrue((new WpNamedLock($process, 'message'))->take());
        self::assertFalse((new WpNamedLock($GLOBALS['wpdb'], 'message'))->take());

        [$kept, $taken, $lock] = $this->onSite($two, static fn (): array => [$store->get('same'), $store->swap('same', null, 'two'), (new WpNamedLock($GLOBALS['wpdb'], 'message'))->take()]);
        self::assertSame([null, true, true], [$kept, $taken, $lock]);
        self::assertSame('one', $store->get('same'));

        NetworkKernel::uninstall();

        self::assertNull($store->get('same'));
        self::assertNull($this->onSite($two, static fn (): ?string => $store->get('same')));
        self::endConnection($process);
    }

    #[Test]
    public function aSiteActivationInstallsTheCurrentSiteOnly(): void
    {
        $two = $this->site('solo');

        NetworkKernel::activate();

        self::assertTrue($this->tableExists(1, 'netk_notes'));
        self::assertFalse($this->tableExists($two, 'netk_notes'));
    }

    #[Test]
    public function anActivationThatThrowsLeavesNoEventAndTheNextOneCompletes(): void
    {
        $sweep = WpSessionGarbageCollector::hookFor(NetworkKernel::COMPONENT);
        NetworkKernel::$throw = true;

        try {
            NetworkKernel::activate();
            self::fail("The plugin's exception reaches WordPress, which leaves the plugin inactive.");
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        self::assertTrue($this->tableExists(1, 'netk_notes'), 'the schema step ran before the plugin step');
        self::assertFalse(wp_next_scheduled($sweep), 'nothing is scheduled');

        NetworkKernel::$throw = false;
        NetworkKernel::activate();

        self::assertNotFalse(wp_next_scheduled($sweep));
        self::assertSame(['activate@1', 'activate@1'], NetworkKernel::$sites);
    }

    #[Test]
    public function aNetworkActivationThatThrowsOnOneSiteSchedulesNothingAnywhere(): void
    {
        $two = $this->site('throws');
        $sweep = WpSessionGarbageCollector::hookFor(NetworkKernel::COMPONENT);
        NetworkKernel::$throwOnSite = $two;

        try {
            NetworkKernel::activate(true);
            self::fail('The exception of the second site reaches WordPress.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        foreach ([1, $two] as $siteId) {
            self::assertFalse($this->onSite($siteId, static fn (): false|int => wp_next_scheduled($sweep)), 'no sweep on site ' . $siteId);
        }

        self::assertSame(1, get_current_blog_id());
    }

    #[Test]
    public function aSiteCreatedLaterOnTheNetworkIsInstalled(): void
    {
        NetworkKernel::activate(true);
        update_site_option('active_sitewide_plugins', [plugin_basename(NetworkKernel::PLUGIN_FILE) => time()]);
        NetworkKernel::init();

        $later = $this->site('later');

        self::assertTrue($this->tableExists($later, 'netk_notes'));
        self::assertTrue($this->tableExists($later, 'netk_messenger_failures'));
        self::assertContains('activate@' . $later, NetworkKernel::$sites);
    }

    #[Test]
    public function aSiteWhoseActivationThrowsIsStillCreatedAndTheNetworkAdminIsTold(): void
    {
        NetworkKernel::activate(true);
        update_site_option('active_sitewide_plugins', [plugin_basename(NetworkKernel::PLUGIN_FILE) => time()]);
        NetworkKernel::init();
        NetworkKernel::$throw = true;
        $option = NetworkKernel::COMPONENT . '_site_activation_failures';

        $broken = 0;
        $log = $this->quietly(function () use (&$broken): void {
            $broken = $this->site('broken');
        });

        self::assertInstanceOf(WP_Site::class, get_site($broken), 'WordPress created the site');
        self::assertContains('activate@' . $broken, NetworkKernel::$sites);
        self::assertTrue($this->tableExists($broken, 'netk_notes'), 'the schema step ran before the plugin step');
        self::assertStringContainsString('could not activate the new site ' . $broken . ':', $log);
        self::assertSame([$broken], get_site_option($option));

        wp_delete_site($broken);

        self::assertFalse(get_site_option($option, false), 'the deleted site takes its notice with it');
    }

    /**
     * The repair of WP-011, "Multisite": a site whose activation failed when
     * the network created it is activated on the next admin request to that
     * site, once the cause is gone; while it keeps failing, it stays listed
     * and the next try waits the retry interval.
     */
    #[Test]
    public function aFailedActivationOfANewSiteIsRepairedOnTheNextAdminRequestToIt(): void
    {
        NetworkKernel::activate(true);
        update_site_option('active_sitewide_plugins', [plugin_basename(NetworkKernel::PLUGIN_FILE) => time()]);
        NetworkKernel::init();
        NetworkKernel::$throw = true;
        $option = NetworkKernel::COMPONENT . '_site_activation_failures';
        $sweep = WpSessionGarbageCollector::hookFor(NetworkKernel::COMPONENT);

        $broken = 0;
        $this->quietly(function () use (&$broken): void {
            $broken = $this->site('repaired');
        });
        self::assertSame([$broken], get_site_option($option));
        self::assertFalse($this->onSite($broken, static fn (): false|int => wp_next_scheduled($sweep)), 'the aborted activation scheduled nothing');

        // A front request to the site repairs nothing.
        NetworkKernel::$sites = [];
        $this->requestOnSite($broken, admin: false);
        self::assertSame([], NetworkKernel::$sites);

        // An admin request while the cause is still there: tried, logged, still listed.
        $log = $this->requestOnSite($broken, admin: true);
        self::assertSame(['activate@' . $broken], NetworkKernel::$sites);
        self::assertStringContainsString('could not repair the activation of the site ' . $broken . ':', $log);
        self::assertSame([$broken], get_site_option($option));

        // The cause is gone, but the retry interval holds the next try back.
        NetworkKernel::$throw = false;
        NetworkKernel::$sites = [];
        $this->requestOnSite($broken, admin: true);
        self::assertSame([], NetworkKernel::$sites, 'within the retry interval');
        self::assertFalse($this->onSite($broken, static fn (): bool => (new WpSiteActivationNotice(NetworkKernel::COMPONENT))->claimRetry()), 'the claim row refuses a second claim');

        // After the interval, the next admin request to the site takes the
        // stale claim over and completes its activation.
        $this->onSite($broken, static fn (): false|int => $GLOBALS['wpdb']->update(
            $GLOBALS['wpdb']->options,
            ['option_value' => (string) (time() - WpSiteActivationNotice::RETRY_INTERVAL)],
            ['option_name' => NetworkKernel::COMPONENT . '_site_activation_retry'],
        ));
        $this->requestOnSite($broken, admin: true);

        self::assertSame(['activate@' . $broken], NetworkKernel::$sites);
        self::assertFalse(get_site_option($option, false), 'the repaired site leaves the list');
        self::assertNotFalse($this->onSite($broken, static fn (): false|int => wp_next_scheduled($sweep)), 'the session sweep is scheduled on the repaired site');
        self::assertTrue($this->tableExists($broken, 'netk_messenger_failures'));
        self::assertNull($this->onSite($broken, static fn (): ?string => $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare(
            "SELECT option_value FROM `{$GLOBALS['wpdb']->options}` WHERE option_name = %s",
            NetworkKernel::COMPONENT . '_site_activation_retry',
        ))), 'a completed repair drops its claim');
    }

    #[Test]
    public function aSiteCreatedOnTheNetworkIsLeftAloneWhenThePluginIsNotActiveThere(): void
    {
        NetworkKernel::activate();
        NetworkKernel::init();

        $other = $this->site('other');

        self::assertFalse($this->tableExists($other, 'netk_notes'));
    }

    #[Test]
    public function aNetworkDeactivationClearsEverySite(): void
    {
        $two = $this->site('off');
        NetworkKernel::activate(true);

        NetworkKernel::deactivate(true);

        foreach ([1, $two] as $siteId) {
            self::assertFalse($this->onSite($siteId, static fn (): false|int => wp_next_scheduled(WpSessionGarbageCollector::hookFor(NetworkKernel::COMPONENT))), 'no sweep on site ' . $siteId);
        }

        self::assertSame(['deactivate@1', 'deactivate@' . $two], array_values(array_filter(NetworkKernel::$sites, static fn (string $call): bool => str_starts_with($call, 'deactivate@'))));
    }

    #[Test]
    public function aNetworkDeactivationKeepsASiteThatActivatedThePluginByItself(): void
    {
        $own = $this->site('own');
        $other = $this->site('other-off');
        NetworkKernel::activate(true);
        // WordPress keeps the plugin active on a site that activated it too.
        $this->onSite($own, static fn (): bool => update_option('active_plugins', [plugin_basename(NetworkKernel::PLUGIN_FILE)]));

        NetworkKernel::deactivate(true);

        $sweep = WpSessionGarbageCollector::hookFor(NetworkKernel::COMPONENT);
        self::assertNotFalse($this->onSite($own, static fn (): false|int => wp_next_scheduled($sweep)), 'the site that activated it keeps its sweep');
        self::assertFalse($this->onSite($other, static fn (): false|int => wp_next_scheduled($sweep)));
        self::assertFalse(wp_next_scheduled($sweep));
        self::assertNotContains('deactivate@' . $own, NetworkKernel::$sites);

        $this->onSite($own, static fn (): bool => delete_option('active_plugins'));
    }

    #[Test]
    public function theUninstallCleansEverySite(): void
    {
        $two = $this->site('gone');
        NetworkKernel::activate(true);

        foreach ([1, $two] as $siteId) {
            $this->onSite($siteId, static fn (): bool => update_option('netk_recurring_state', 'x') && update_option('netk_rewrite_fingerprint', 'x'));
        }

        // Site $two never ran Action Scheduler, so it has none of its
        // tables: the uninstall cancels nothing there and queries nothing,
        // so wpdb logs no error.
        $output = $this->quietly(NetworkKernel::uninstall(...));

        self::assertStringNotContainsString('database error', $output);

        foreach ([1, $two] as $siteId) {
            self::assertFalse($this->tableExists($siteId, 'netk_messenger_failures'), 'the failure table is dropped on site ' . $siteId);
            self::assertFalse($this->onSite($siteId, static fn (): false|int => wp_next_scheduled(WpSessionGarbageCollector::hookFor(NetworkKernel::COMPONENT))), 'no sweep on site ' . $siteId);
            self::assertFalse($this->onSite($siteId, static fn (): mixed => get_option('netk_recurring_state')), 'no recurring state on site ' . $siteId);
            self::assertFalse($this->onSite($siteId, static fn (): mixed => get_option('netk_rewrite_fingerprint')), 'no rewrite fingerprint on site ' . $siteId);
        }

        self::assertSame(['uninstall@1', 'uninstall@' . $two], array_values(array_filter(NetworkKernel::$sites, static fn (string $call): bool => str_starts_with($call, 'uninstall@'))));
    }

    #[Test]
    #[DataProvider('transactions')]
    public function anUninstallWhileAnotherPluginSavesLeavesEverySiteAsItWasAndTheNextOneCleansAll(bool $direct): void
    {
        global $wpdb;

        $two = $this->site('saving');
        NetworkKernel::activate(true);
        NetworkKernel::$dropTables = true;
        $answer = static fn (): Closure => static fn (string $message, string $title, array $arguments): never => throw new DomainException($message, $arguments['response']);
        add_filter('wp_die_handler', $answer);
        $other = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'orders_'));

        try {
            $direct ? $wpdb->query('START TRANSACTION') : null;
            $direct ? NetworkKernel::uninstall() : $other->transaction(NetworkKernel::uninstall(...));
            self::fail('The uninstall ran in the transaction of another plugin.');
        } catch (DomainException $refused) {
            self::assertStringContainsString('Nothing was removed. Try again.', $refused->getMessage());
            self::assertSame(409, $refused->getCode());
        } finally {
            remove_filter('wp_die_handler', $answer);
            $wpdb->query('ROLLBACK');
        }

        foreach ([1, $two] as $siteId) {
            self::assertTrue($this->tableExists($siteId, 'netk_notes'), 'the table of the plugin on site ' . $siteId);
            self::assertTrue($this->tableExists($siteId, 'netk_messenger_failures'), 'the failure table on site ' . $siteId);
            self::assertNotFalse($this->onSite($siteId, static fn (): false|int => wp_next_scheduled(WpSessionGarbageCollector::hookFor(NetworkKernel::COMPONENT))));
            self::assertSame('1', (string) $this->onSite($siteId, static fn (): mixed => get_option('netk_schema_version')));
        }

        self::assertNotContains('uninstall@1', NetworkKernel::$sites);

        NetworkKernel::uninstall();

        foreach ([1, $two] as $siteId) {
            self::assertFalse($this->tableExists($siteId, 'netk_notes'));
            self::assertFalse($this->tableExists($siteId, 'netk_messenger_failures'));
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function transactions(): iterable
    {
        yield 'of a plugin with the library' => [false];

        yield 'opened straight through $wpdb' => [true];
    }

    /** WordPress drops the tables of the site in the same request, so nothing waits there. */
    #[Test]
    public function aSiteDeletedWhileAnotherPluginSavesLosesTheTablesOfThePluginToo(): void
    {
        global $wpdb;

        $doomed = $this->site('doomed-saving');
        NetworkKernel::activate(true);
        NetworkKernel::init();

        $this->quietly(static function () use ($wpdb, $doomed): void {
            try {
                (new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'orders_')))->transaction(static fn (): mixed => wp_delete_site($doomed));
            } catch (WordPressDatabaseException) {
                // The server ended the transaction of the other, which is told.
            }
        });

        self::assertNull(get_site($doomed));
        self::assertFalse($this->tableExists($doomed, 'netk_notes'));
        self::assertFalse($this->tableExists($doomed, 'netk_messenger_failures'));
    }

    #[Test]
    public function aReinstallAfterTheUninstallGetsTheFailureTableBack(): void
    {
        $two = $this->site('again');
        NetworkKernel::activate(true);
        NetworkKernel::uninstall();

        // The uninstall keeps the tables of the plugin and their version, so
        // the reinstall is not behind: the failure table still comes back.
        NetworkKernel::activate(true);

        foreach ([1, $two] as $siteId) {
            self::assertTrue($this->tableExists($siteId, 'netk_messenger_failures'), 'the failure table on site ' . $siteId);
        }
    }

    #[Test]
    public function theUninstallTakesTheVisitorsOfEverySiteAndTheVersionOnlyWithTheTables(): void
    {
        $two = $this->site('visitors');
        NetworkKernel::activate(true);
        $name = WpSessionStorage::transientName(NetworkKernel::COMPONENT, str_repeat('a', 40));
        $other = WpSessionStorage::transientName('session-other', str_repeat('a', 40));

        foreach ([1, $two] as $siteId) {
            $this->onSite($siteId, static fn (): bool => set_transient($name, '{}', 3600) && set_transient($other, '{}', 3600));
        }

        NetworkKernel::uninstall();

        foreach ([1, $two] as $siteId) {
            self::assertFalse($this->onSite($siteId, static fn (): mixed => get_transient($name)), 'a visitor on site ' . $siteId);
            self::assertSame('{}', $this->onSite($siteId, static fn (): mixed => get_transient($other)), 'the visitor of another plugin');
            self::assertSame('1', (string) $this->onSite($siteId, static fn (): mixed => get_option('netk_schema_version')), 'the version of the tables that stay on site ' . $siteId);
            $this->onSite($siteId, static fn (): bool => delete_transient($other));
        }

        NetworkKernel::$dropTables = true;
        NetworkKernel::uninstall();

        foreach ([1, $two] as $siteId) {
            self::assertFalse($this->tableExists($siteId, 'netk_notes'));
            self::assertFalse($this->onSite($siteId, static fn (): mixed => get_option('netk_schema_version')), 'the version on site ' . $siteId);
        }
    }

    #[Test]
    public function aDeletedSiteTakesThePluginsTablesWithIt(): void
    {
        $doomed = $this->site('doomed');
        NetworkKernel::activate(true);
        NetworkKernel::init();
        self::assertTrue($this->tableExists($doomed, 'netk_notes'));

        $output = $this->quietly(static fn () => wp_delete_site($doomed));

        self::assertStringNotContainsString('database error', $output);
        self::assertFalse($this->tableExists($doomed, 'netk_notes'));
        self::assertFalse($this->tableExists($doomed, 'netk_messenger_failures'));
        self::assertTrue($this->tableExists(1, 'netk_notes'), "another site's table stays");
    }

    /**
     * What `$run` wrote to the PHP error log, where wpdb reports a database
     * error.
     */
    private function quietly(callable $run): string
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'netk-log');
        $previous = ini_set('error_log', $log);

        try {
            $run();
        } finally {
            ini_set('error_log', (string) $previous);
        }

        $output = (string) file_get_contents($log);
        unlink($log);

        return $output;
    }

    /**
     * A new request of the plugin on `$siteId`: the kernel is initialised
     * again, as `plugins_loaded` does, on the site's admin or its front. The
     * admin is the screen WordPress sets in `wp-admin`, which `is_admin()`
     * reads. Returns what the request wrote to the PHP error log.
     */
    private function requestOnSite(int $siteId, bool $admin): string
    {
        WpKernel::resetAll();
        $this->removeHooks();

        require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';

        require_once ABSPATH . 'wp-admin/includes/screen.php';

        return $this->quietly(fn (): mixed => $this->onSite($siteId, static function () use ($admin): void {
            $GLOBALS['current_screen'] = $admin ? WP_Screen::get('dashboard') : null;

            try {
                NetworkKernel::init();
            } finally {
                unset($GLOBALS['current_screen']);
            }
        }));
    }

    private function site(string $path): int
    {
        $siteId = wp_insert_site(['domain' => 'localhost', 'path' => '/' . $path . '/']);
        self::assertIsInt($siteId);
        $this->created[] = $siteId;

        return $siteId;
    }

    private function tableExists(int $siteId, string $table): bool
    {
        global $wpdb;

        $name = $wpdb->get_blog_prefix($siteId) . $table;

        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($name))) === $name;
    }

    /**
     * @template T
     *
     * @param callable(): T $read
     *
     * @return T
     */
    private function onSite(int $siteId, callable $read): mixed
    {
        switch_to_blog($siteId);

        try {
            return $read();
        } finally {
            restore_current_blog();
        }
    }

    /**
     * The network hooks a test's init() added, so the next test starts
     * without them.
     */
    private function removeHooks(): void
    {
        foreach (['wp_initialize_site', 'wp_uninitialize_site', 'wpmu_drop_tables'] as $hook) {
            remove_all_filters($hook, $hook === 'wpmu_drop_tables' ? false : ($hook === 'wp_initialize_site' ? 100 : 5));
        }

        remove_all_filters('network_admin_notices');
    }
}
