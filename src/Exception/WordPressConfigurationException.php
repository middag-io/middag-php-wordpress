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
 * A product configuration WordPress cannot run: a messenger transport DSN, a
 * failure transport, a recurring declaration or a missing Action Scheduler
 * (WP-010). It fails the compile or the boot, never a request.
 *
 * @api
 */
final class WordPressConfigurationException extends WordPressAdapterException {}
