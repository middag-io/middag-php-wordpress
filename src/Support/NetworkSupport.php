<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Support;

/**
 * Thin wrapper over WordPress's multisite functions, for the kernel's
 * lifecycle: the sites of the network, the switch to one of them, and
 * whether a plugin is active on the whole network (WP-011, "Multisite").
 *
 * On a single site, {@see sites()} is empty and {@see networkActive()} is
 * false.
 *
 * @internal
 */
final class NetworkSupport
{
    /** The sites of the network the request runs on. */
    public const string CURRENT_NETWORK = 'current';

    /** The sites of every network of the install. */
    public const string EVERY_NETWORK = 'every';

    public static function isMultisite(): bool
    {
        return \function_exists('is_multisite') && is_multisite();
    }

    /**
     * The id of every site of the current network, or of every network of
     * the install with `$everyNetwork`, with no page limit (`get_sites()`
     * returns 100 by default, and every network without `network_id`).
     *
     * @return list<int>
     */
    public static function sites(bool $everyNetwork = false): array
    {
        if (!self::isMultisite()) {
            return [];
        }

        $query = ['fields' => 'ids', 'number' => 0];

        if (!$everyNetwork) {
            $query['network_id'] = get_current_network_id();
        }

        return array_values(array_map(intval(...), get_sites($query)));
    }

    /**
     * Run `$callback` on the site `$siteId`, then switch back, also when it
     * throws.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public static function onSite(int $siteId, callable $callback): mixed
    {
        switch_to_blog($siteId);

        try {
            return $callback();
        } finally {
            restore_current_blog();
        }
    }

    /**
     * Whether the plugin of `$pluginFile` is active on the current site by
     * itself (`active_plugins`), apart from a network activation.
     */
    public static function activeOnSite(string $pluginFile): bool
    {
        $active = get_option('active_plugins', []);

        return \is_array($active) && \in_array(plugin_basename($pluginFile), $active, true);
    }

    /**
     * Whether the plugin of `$pluginFile` is active on the whole network
     * (`active_sitewide_plugins`), without loading `wp-admin/includes/plugin.php`.
     */
    public static function networkActive(string $pluginFile): bool
    {
        if (!self::isMultisite()) {
            return false;
        }

        $active = get_site_option('active_sitewide_plugins', []);

        return \is_array($active) && isset($active[plugin_basename($pluginFile)]);
    }
}
