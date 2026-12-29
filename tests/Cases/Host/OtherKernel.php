<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Host;

/** A second plugin in the same request. */
final class OtherKernel extends CaseKernel
{
    protected static function facadeBase(): string
    {
        return OtherFacade::class;
    }

    protected static function hookFacade(): string
    {
        return OtherHooks::class;
    }

    protected static function modelBase(): string
    {
        return OtherModel::class;
    }
}
