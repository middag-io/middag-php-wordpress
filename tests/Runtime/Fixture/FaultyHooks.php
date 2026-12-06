<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture;

use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Contract\HookRegisterInterface;
use Middag\WordPress\Support\HookSupport;
use RuntimeException;

/**
 * The hook class of {@see FaultyKernel}: adds one action and one filter, and
 * throws after them when the kernel fails at the hook classes.
 *
 * @internal
 */
final class FaultyHooks implements HookRegisterInterface
{
    public function __invoke(): void {}

    public function register(HookManagerInterface $hooks): void
    {
        HookSupport::addAction('save_post', [self::class, 'onSave'], 11);
        HookSupport::addFilter('the_title', 'Middag\WordPress\Tests\Runtime\Fixture\faulty_title');

        if (FaultyKernel::$failAt === FaultyKernel::HOOK_CLASSES) {
            throw new RuntimeException('hook classes failed');
        }
    }

    public static function onSave(): void {}

    public function filter(string $value): string
    {
        return $value;
    }
}

/**
 * @internal
 */
function faulty_title(string $title): string
{
    return $title;
}
