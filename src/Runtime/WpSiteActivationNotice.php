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

use Middag\WordPress\Support\HookSupport;
use Middag\WordPress\Support\TransientSupport;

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
     * {@see self::RETRY_INTERVAL}, held in a transient of the current site.
     */
    public function claimRetry(): bool
    {
        $key = $this->componentName . '_site_activation_retry';

        if (TransientSupport::get($key) !== false) {
            return false;
        }

        TransientSupport::set($key, time(), self::RETRY_INTERVAL);

        return true;
    }

    /**
     * Forgets the last repair of the current site, after it completed.
     */
    public function releaseRetry(): void
    {
        TransientSupport::delete($this->componentName . '_site_activation_retry');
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

    private function optionName(): string
    {
        return $this->componentName . '_site_activation_failures';
    }
}
