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

use Middag\WordPress\Tests\Runtime\Fixture\AcmeFacade;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeHookFacade;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeModel;

/**
 * A product with its own facade and Model slots.
 *
 * @internal
 */
final class AcmeTransactionKernel extends TransactionKernel
{
    public const string COMPONENT = 'tx-acme';

    protected static function facadeBase(): string
    {
        return AcmeFacade::class;
    }

    protected static function hookFacade(): string
    {
        return AcmeHookFacade::class;
    }

    protected static function modelBase(): string
    {
        return AcmeModel::class;
    }
}
