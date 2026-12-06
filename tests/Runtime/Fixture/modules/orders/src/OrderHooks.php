<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Fixture\Orders;

use Middag\Framework\Kernel\Contract\HookRegisterInterface;
use Middag\WordPress\Tests\Runtime\Fixture\BootRecorder;

/**
 * @internal
 */
final class OrderHooks implements HookRegisterInterface
{
    public static function register(): void
    {
        BootRecorder::$events[] = 'hooks';
    }
}
