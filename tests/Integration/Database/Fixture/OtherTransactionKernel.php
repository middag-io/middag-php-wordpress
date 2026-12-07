<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Database\Fixture;

use Middag\WordPress\Tests\Runtime\Fixture\OtherFacade;
use Middag\WordPress\Tests\Runtime\Fixture\OtherHookFacade;
use Middag\WordPress\Tests\Runtime\Fixture\OtherModel;

/**
 * A product with its own facade and Model slots.
 *
 * @internal
 */
final class OtherTransactionKernel extends TransactionKernel
{
    public const string COMPONENT = 'tx-other';

    protected static function facadeBase(): string
    {
        return OtherFacade::class;
    }

    protected static function hookFacade(): string
    {
        return OtherHookFacade::class;
    }

    protected static function modelBase(): string
    {
        return OtherModel::class;
    }
}
