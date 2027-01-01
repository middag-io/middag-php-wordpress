<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Exception;

use Middag\Framework\Exception\MiddagInfrastructureException;

/**
 * Base exception for every failure the WordPress adapter raises on its own.
 *
 * It covers adapter-level failures, such as hook discovery and settings
 * rendering. A failure of the database is a {@see WordPressDatabaseException},
 * which extends the persistence exception of the framework. It extends the framework infrastructure
 * exception, so `catch (MiddagException)` and `catch (RuntimeException)` keep
 * catching it.
 *
 * @api
 */
class WordPressAdapterException extends MiddagInfrastructureException {}
