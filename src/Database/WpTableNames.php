<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Database;

use InvalidArgumentException;
use stdClass;
use wpdb;

/**
 * Maps a logical table name to the physical name `$wpdb->prefix . <plugin prefix> . <name>`.
 *
 * The schema adapter, the SQL dialect and the connection adapter all take the
 * same instance, so they agree on one physical name. The `$wpdb->prefix` is read
 * on each call, so the answer follows `switch_to_blog()`.
 *
 * The logical name is untrusted input and ends up in SQL text: anything that is
 * not a bare identifier (`[A-Za-z_][A-Za-z0-9_]*`) is refused, never escaped. The
 * full physical name, and every column or key identifier, is at most 64 characters.
 * Every path to a physical name goes through {@see self::physical()}.
 *
 * A name that already starts with the full prefix (`$wpdb->prefix` or
 * `$wpdb->base_prefix`, then the plugin prefix) is still prefixed again, and
 * WordPress is told through `_doing_it_wrong()`, once per name and instance:
 * the caller passed a physical name where a logical one was expected. With an
 * empty plugin prefix nothing is reported, because a logical name may begin
 * with the site prefix.
 *
 * @api
 */
final readonly class WpTableNames
{
    /**
     * The names already checked for a doubled prefix, keyed by the site
     * prefix and the name, as the keys of `$checked->names`: each is checked
     * once per site prefix, and a doubled one is reported once.
     */
    private stdClass $checked;

    /**
     * @param string $pluginPrefix prefix of the plugin's own tables, `[a-z0-9_]*`
     *
     * @throws InvalidArgumentException when the plugin prefix is malformed
     */
    public function __construct(
        private wpdb $wpdb,
        private string $pluginPrefix,
    ) {
        if (preg_match('/^[a-z0-9_]*$/D', $pluginPrefix) !== 1) {
            throw new InvalidArgumentException(sprintf('Plugin table prefix "%s" must match [a-z0-9_]*.', WpSqlIdentifier::excerpt($pluginPrefix)));
        }

        $this->checked = new stdClass();
        $this->checked->names = [];
    }

    /**
     * The prefix of the plugin's own tables: what tells its boundaries from the
     * ones of another plugin on the same connection.
     *
     * @internal
     */
    public function pluginPrefix(): string
    {
        return $this->pluginPrefix;
    }

    /**
     * Physical name of a logical table: always `$wpdb->prefix`, the plugin
     * prefix and the name. Only a logical name is accepted; a physical name
     * is prefixed again, because whether a name already carries the prefix
     * cannot be told apart from a logical name that begins with the same
     * letters (`acme_events` on a site whose prefix is `a`). A name that
     * starts with the full prefix is reported once through `_doing_it_wrong()`.
     *
     * @throws InvalidArgumentException when the name is not a bare identifier, or the physical name exceeds 64 characters
     */
    public function physical(string $logicalName): string
    {
        if (!WpSqlIdentifier::isValid($logicalName)) {
            throw new InvalidArgumentException(sprintf('Table name "%s" must match [A-Za-z_][A-Za-z0-9_]{0,63}.', WpSqlIdentifier::excerpt($logicalName)));
        }

        $this->reportDoubledPrefix($logicalName);

        $physical = $this->wpdb->prefix . $this->pluginPrefix . $logicalName;

        if (strlen($physical) > WpSqlIdentifier::MAX_LENGTH) {
            throw new InvalidArgumentException(sprintf('Physical table name "%s" is longer than %d characters.', WpSqlIdentifier::excerpt($physical), WpSqlIdentifier::MAX_LENGTH));
        }

        return $physical;
    }

    /**
     * Tells WordPress, once per name, that a name already carries the full
     * prefix: the table it gets is `wp_acme_wp_acme_orders`, not
     * `wp_acme_orders`. The name is still prefixed again.
     */
    private function reportDoubledPrefix(string $name): void
    {
        if ($this->pluginPrefix === '') {
            return;
        }

        // The answer depends on the site prefix, which switch_to_blog() changes.
        $key = $this->wpdb->prefix . '|' . $name;

        if (isset($this->checked->names[$key])) {
            return;
        }

        $this->checked->names[$key] = true;
        $basePrefix = $this->basePrefix();

        foreach ($basePrefix === $this->wpdb->prefix ? [$basePrefix] : [$this->wpdb->prefix, $basePrefix] as $sitePrefix) {
            $fullPrefix = $sitePrefix . $this->pluginPrefix;

            if ($sitePrefix === '' || \strlen($name) <= \strlen($fullPrefix) || !str_starts_with($name, $fullPrefix)) {
                continue;
            }

            if (\function_exists('_doing_it_wrong')) {
                _doing_it_wrong(
                    self::class . '::physical',
                    sprintf(
                        'The table name "%s" already starts with the table prefix "%s", and the prefix is added again, which names the table "%s". Pass the logical name "%s" to the connection, the SQL dialect or the schema adapter.',
                        $name,
                        $fullPrefix,
                        $this->wpdb->prefix . $this->pluginPrefix . $name,
                        substr($name, \strlen($fullPrefix)),
                    ),
                    '2.0.0',
                );
            }

            return;
        }
    }

    /**
     * The network's base prefix on multisite (`wp_` on every site), or an
     * empty string when the connection has none.
     */
    private function basePrefix(): string
    {
        // Untyped on wpdb, and null until wpdb::set_prefix() ran.
        $basePrefix = $this->wpdb->base_prefix;

        return \is_string($basePrefix) ? $basePrefix : '';
    }
}
