<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Host;

use Middag\Framework\Kernel\Facade\HookFacade;

final class OtherHooks extends HookFacade
{
    protected static function facadeSlot(): string
    {
        return OtherFacade::class;
    }
}
