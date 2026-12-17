<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Runtime;

use Middag\WordPress\Support\CacheSupport;
use Middag\WordPress\Support\GlobalsSupport;
use Middag\WordPress\Support\HookSupport;
use wpdb;

/**
 * The network admin notice of the sites a plugin could not activate when
 * WordPress created them (WP-011, "Multisite").
 *
 * WordPress runs `wp_initialize_site` after it created the site, and offers
 * no way to refuse it there: the kernel catches what the plugin's activation
 * throws on that path, logs it and records the site here. The list is a
 * network option, `<component>_site_activation_failures`, so the notice
 * survives the redirect that follows the creation of a site. A later
 * activation that completes on the site, or the deletion of the site, takes
 * it off the list.
 *
 * The repair: the kernel runs the activation of a listed site again on the
 * next admin request to that site ({@see WpKernel::init()}), at most once per
 * {@see self::RETRY_INTERVAL} seconds while it keeps failing
 * ({@see claimRetry()}). A network activation repairs every listed site too.
 *
 * The notice prints on `network_admin_notices` for a user who can manage
 * network plugins, with fixed, escaped text that names the plugin and the
 * site ids. It never shows the exception message or a file path: those are
 * in the error log only.
 *
 * @internal
 */
final readonly class WpSiteActivationNotice
{
    /** The seconds between two repairs of one site while its activation keeps failing. */
    public const int RETRY_INTERVAL = 300;

    public function __construct(
        private string $componentName,
    ) {}

    public function register(): void
    {
        HookSupport::addAction('network_admin_notices', $this->render(...));
    }

    public function record(int $siteId): void
    {
        $sites = $this->sites();

        if (!\in_array($siteId, $sites, true)) {
            $sites[] = $siteId;
            update_site_option($this->optionName(), $sites);
        }
    }

    public function lists(int $siteId): bool
    {
        return \in_array($siteId, $this->sites(), true);
    }

    /**
     * Whether the current site may run its repair now: true at most once per
     * {@see self::RETRY_INTERVAL}, for one request only.
     *
     * The claim is a row of the current site's options table,
     * `<component>_site_activation_retry`, whose value is the time it was
     * taken. The row is written with `INSERT IGNORE`, as
     * `WP_Upgrader::create_lock()` does, so of two requests that claim at the
     * same time the database lets one through. `add_option()` would not: it
     * writes with `ON DUPLICATE KEY UPDATE`, which succeeds for both. A claim
     * older than the interval is taken over by the one request whose delete
     * removes that exact row. Without a `$wpdb` no claim is given.
     */
    public function claimRetry(): bool
    {
        $wpdb = GlobalsSupport::wpdb();

        if (!$wpdb instanceof wpdb) {
            return false;
        }

        $lock = $this->retryOption();

        if ($this->insertClaim($wpdb, $lock)) {
            return true;
        }

        $taken = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s", $lock));

        if (!is_numeric($taken) || time() - (int) $taken < self::RETRY_INTERVAL) {
            return false;
        }

        if ($wpdb->delete($wpdb->options, ['option_name' => $lock, 'option_value' => $taken]) !== 1) {
            return false;
        }

        return $this->insertClaim($wpdb, $lock);
    }

    /**
     * Forgets the last repair of the current site, after it completed.
     */
    public function releaseRetry(): void
    {
        $wpdb = GlobalsSupport::wpdb();

        if (!$wpdb instanceof wpdb) {
            return;
        }

        $lock = $this->retryOption();
        $wpdb->delete($wpdb->options, ['option_name' => $lock]);
        CacheSupport::delete($lock, 'options');
    }

    /**
     * @param list<int> $siteIds
     */
    public function clear(array $siteIds): void
    {
        $sites = $this->sites();

        if ($sites === []) {
            return;
        }

        $kept = array_values(array_diff($sites, $siteIds));

        if ($kept === $sites) {
            return;
        }

        if ($kept === []) {
            delete_site_option($this->optionName());

            return;
        }

        update_site_option($this->optionName(), $kept);
    }

    public function render(): void
    {
        $sites = $this->sites();

        if ($sites === [] || !current_user_can('manage_network_plugins')) {
            return;
        }

        printf(
            '<div class="notice notice-error"><p>%s</p></div>',
            esc_html(sprintf(
                'The plugin "%s" could not finish its activation on the site(s) %s, created while it was active on the network. The error is in the PHP error log; once it is resolved, the activation runs again on the next admin request to that site (at most every five minutes), or deactivate and activate the plugin on the network again.',
                $this->componentName,
                implode(', ', $sites),
            )),
        );
    }

    /**
     * @return list<int>
     */
    private function sites(): array
    {
        $stored = get_site_option($this->optionName(), []);

        if (!\is_array($stored)) {
            return [];
        }

        return array_values(array_filter($stored, static fn (mixed $id): bool => \is_int($id) && $id > 0));
    }

    private function insertClaim(wpdb $wpdb, string $lock): bool
    {
        $sql = $wpdb->prepare(
            "INSERT IGNORE INTO `{$wpdb->options}` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'no')",
            $lock,
            (string) time(),
        );

        // prepare() answers null when it refuses the query; query() never sees it.
        $inserted = \is_string($sql) ? $wpdb->query($sql) : false;

        return $inserted === 1;
    }

    private function retryOption(): string
    {
        return $this->componentName . '_site_activation_retry';
    }

    private function optionName(): string
    {
        return $this->componentName . '_site_activation_failures';
    }
}
