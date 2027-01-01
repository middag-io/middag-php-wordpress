<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Bus;

use Middag\WordPress\Exception\WordPressConfigurationException;
use wpdb;

/**
 * The definition of the plugin's failure table (WP-010, rule 17). The table
 * is the consumer's: `WpSchemaUpgrader::forPlugin()` creates it with
 * `dbDelta()` when `WpPluginOptions::$failureTable` is set, and
 * `WpMessengerUninstaller` drops it.
 *
 * Its name is `<table prefix>messenger_failures` ({@see forPrefix()}), never
 * a name the plugin chooses: every name this class accepts ends with
 * {@see SUFFIX}, which no WordPress table does, so no table it creates,
 * checks or drops is one of WordPress.
 *
 * `claim_token` and `claimed_until` are the claim of a retry: a runner takes a
 * row with one conditional `UPDATE`, so two runners never run the same failed
 * message (rule 16). `available_at` is the time a delayed retry becomes
 * available again.
 *
 * The table keeps the content of each failed message until somebody retries or
 * removes it, and the library runs no retention over it. A payload never carries
 * a secret, and the plugin sets the retention. The table is in the privacy tool of
 * WordPress by itself; a message that carries data of a person says whose it is
 * (rule 21).
 *
 * @api
 */
final class WpFailureTable
{
    /** The end of every failure table name. */
    public const string SUFFIX = 'messenger_failures';

    /** The name after the site prefix: the plugin's table prefix, then {@see SUFFIX}. */
    public const string PATTERN = '/^[a-z][a-z0-9_]{0,22}messenger_failures$/D';

    /**
     * The failure table of a plugin: its table prefix, then {@see SUFFIX}.
     *
     * @throws WordPressConfigurationException when the prefix does not start with a letter or is longer than 23 characters
     */
    public static function forPrefix(string $tablePrefix): string
    {
        $table = $tablePrefix . self::SUFFIX;
        self::assertName($table);

        return $table;
    }

    /**
     * @throws WordPressConfigurationException when the name does not match {@see PATTERN}
     */
    public static function assertName(string $table): void
    {
        if (preg_match(self::PATTERN, $table) !== 1) {
            throw new WordPressConfigurationException('The failure table name is the plugin table prefix (a letter, then at most 22 of [a-z0-9_]) followed by messenger_failures, without the site prefix.');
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
            . "  available_at bigint(20) unsigned NOT NULL DEFAULT 0,\n"
            . "  PRIMARY KEY  (id),\n"
            . "  KEY created_gmt (created_gmt),\n"
            . "  KEY available_at (available_at)\n"
            . ') ' . $wpdb->get_charset_collate() . ';';
    }
}
