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

use Symfony\Component\Messenger\Exception\ExceptionInterface;

/**
 * A messenger transport of WordPress could not write a message: Action
 * Scheduler or WP-Cron refused the schedule, the argument is too long, the
 * user stamp is not a valid id, or the failure table refused the row
 * (WP-010). Nothing was scheduled or written.
 *
 * @api
 */
final class WpTransportException extends WordPressAdapterException implements ExceptionInterface {}
