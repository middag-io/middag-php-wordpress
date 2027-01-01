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

use Middag\Framework\Exception\MiddagDuplicateRecordException;
use Middag\Framework\Exception\MiddagPersistenceException;

/**
 * Raised when the $wpdb-backed connection adapter reports a database failure.
 *
 * It is the persistence failure of the framework, so code that works on every
 * host catches {@see MiddagPersistenceException}. A write that repeats a key
 * raises {@see MiddagDuplicateRecordException} instead, with this one as its
 * previous.
 *
 * @api
 */
final class WordPressDatabaseException extends MiddagPersistenceException {}
