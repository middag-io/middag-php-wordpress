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
 * Maps a logical table name to the physical name `$wpdb->prefix . <product prefix> . <name>`.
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
     * @param string $productPrefix prefix of the product's own tables, `[a-z0-9_]*`
     *
     * @throws InvalidArgumentException when the product prefix is malformed
     */
    public function __construct(
        private wpdb $wpdb,
        private string $productPrefix,
    ) {
        if (preg_match('/^[a-z0-9_]*$/D', $productPrefix) !== 1) {
            throw new InvalidArgumentException(sprintf('Product table prefix "%s" must match [a-z0-9_]*.', WpSqlIdentifier::excerpt($productPrefix)));
        }
    }

    /**
     * Physical name of a logical table. A name that already starts with the
     * prefix and the product prefix is returned unchanged.
     *
     * @throws InvalidArgumentException when the name is not a bare identifier, or the physical name exceeds 64 characters
     */
    public function physical(string $logicalName): string
    {
        if (!WpSqlIdentifier::isValid($logicalName)) {
            throw new InvalidArgumentException(sprintf('Table name "%s" must match [A-Za-z_][A-Za-z0-9_]{0,63}.', WpSqlIdentifier::excerpt($logicalName)));
        }

        $prefix = $this->wpdb->prefix . $this->productPrefix;
        $physical = $prefix !== '' && str_starts_with($logicalName, $prefix) ? $logicalName : $prefix . $logicalName;

        if (strlen($physical) > WpSqlIdentifier::MAX_LENGTH) {
            throw new InvalidArgumentException(sprintf('Physical table name "%s" is longer than %d characters.', WpSqlIdentifier::excerpt($physical), WpSqlIdentifier::MAX_LENGTH));
        }

        return $physical;
    }
}
