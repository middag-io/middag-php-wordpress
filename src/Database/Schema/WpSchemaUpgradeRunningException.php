<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Database\Schema;

use Middag\Framework\Exception\MiddagPersistenceException;

/**
 * Another request or command runs the upgrade of the same tables now. Nothing
 * was applied by this one: run it again when the other ends.
 *
 * @api
 */
final class WpSchemaUpgradeRunningException extends MiddagPersistenceException
{
    /** The code of the refusal, for who shows it. */
    public const string CODE = 'migration_running';

    public function __construct()
    {
        parent::__construct('Another request or command is upgrading the tables of this plugin. Nothing was applied by this one: run it again when the other ends.');
    }

    public function getErrorCode(): string
    {
        return self::CODE;
    }
}
