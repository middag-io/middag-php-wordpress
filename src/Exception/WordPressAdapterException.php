<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Exception;

use Middag\Framework\Exception\MiddagInfrastructureException;

/**
 * Base exception for every failure the WordPress adapter raises on its own.
 *
 * It covers adapter-level failures: database access through `$wpdb`, hook
 * discovery and settings rendering. It extends the framework infrastructure
 * exception, so `catch (MiddagException)` and `catch (RuntimeException)` keep
 * catching it.
 *
 * @api
 */
class WordPressAdapterException extends MiddagInfrastructureException {}
