<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Database;

use InvalidArgumentException;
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
 * @api
 */
final readonly class WpTableNames
{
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
    }

    /**
     * Physical name of a logical table: always `$wpdb->prefix`, the plugin
     * prefix and the name. Only a logical name is accepted; a physical name
     * is prefixed again, because whether a name already carries the prefix
     * cannot be told apart from a logical name that begins with the same
     * letters (`acme_events` on a site whose prefix is `a`).
     *
     * @throws InvalidArgumentException when the name is not a bare identifier, or the physical name exceeds 64 characters
     */
    public function physical(string $logicalName): string
    {
        if (!WpSqlIdentifier::isValid($logicalName)) {
            throw new InvalidArgumentException(sprintf('Table name "%s" must match [A-Za-z_][A-Za-z0-9_]{0,63}.', WpSqlIdentifier::excerpt($logicalName)));
        }

        $physical = $this->wpdb->prefix . $this->pluginPrefix . $logicalName;

        if (strlen($physical) > WpSqlIdentifier::MAX_LENGTH) {
            throw new InvalidArgumentException(sprintf('Physical table name "%s" is longer than %d characters.', WpSqlIdentifier::excerpt($physical), WpSqlIdentifier::MAX_LENGTH));
        }

        return $physical;
    }
}
