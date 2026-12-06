<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Bus;

use Middag\WordPress\Exception\WordPressConfigurationException;
use wpdb;

/**
 * The definition of the product's failure table (WP-010, rule 17). The table
 * is the consumer's: `WpSchemaUpgrader::forProduct()` creates it with
 * `dbDelta()` when `WpProductOptions::$failureTable` is set, and
 * `WpMessengerUninstaller` drops it.
 *
 * `claim_token` and `claimed_until` are the claim of a retry: a runner takes a
 * row with one conditional `UPDATE`, so two runners never run the same failed
 * message (rule 16).
 *
 * @api
 */
final class WpFailureTable
{
    /** The name after the site prefix. */
    public const string PATTERN = '/^[a-z][a-z0-9_]{0,40}$/D';

    /**
     * @throws WordPressConfigurationException when the name does not match {@see PATTERN}
     */
    public static function assertName(string $table): void
    {
        if (preg_match(self::PATTERN, $table) !== 1) {
            throw new WordPressConfigurationException('The failure table name must match ^[a-z][a-z0-9_]{0,40}$, without the site prefix.');
        }
    }

    /**
     * The physical name, resolved at call time so `switch_to_blog()` reaches
     * the site's own table.
     */
    public static function name(wpdb $wpdb, string $table): string
    {
        self::assertName($table);

        return $wpdb->prefix . $table;
    }

    /**
     * A `dbDelta()`-formatted statement: two spaces after `PRIMARY KEY`, one
     * column or key per line.
     */
    public static function createSql(wpdb $wpdb, string $table): string
    {
        return 'CREATE TABLE ' . self::name($wpdb, $table) . " (\n"
            . "  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n"
            . "  body longtext NOT NULL,\n"
            . "  headers longtext NOT NULL,\n"
            . "  transport varchar(100) NOT NULL,\n"
            . "  created_gmt datetime NOT NULL,\n"
            . "  claim_token varchar(32) NOT NULL DEFAULT '',\n"
            . "  claimed_until bigint(20) unsigned NOT NULL DEFAULT 0,\n"
            . "  PRIMARY KEY  (id),\n"
            . "  KEY created_gmt (created_gmt)\n"
            . ') ' . $wpdb->get_charset_collate() . ';';
    }
}
