<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Exception;

/**
 * Raised when the $wpdb-backed connection adapter reports a database failure.
 *
 * @api
 */
final class WordPressDatabaseException extends WordPressAdapterException {}
