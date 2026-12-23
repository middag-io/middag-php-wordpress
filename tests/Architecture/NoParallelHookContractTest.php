<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Architecture;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-011, "Events and hooks": hook classes implement the framework's
 * `HookRegisterInterface`; the library has no contract of its own.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoParallelHookContractTest extends TestCase
{
    #[Test]
    public function hookRegistrarAndHookInterfaceDoNotExist(): void
    {
        self::assertFalse(class_exists('Middag\WordPress\Hook\HookRegistrar'));
        self::assertFalse(interface_exists('Middag\WordPress\Hook\Contract\HookInterface'));
        self::assertDirectoryDoesNotExist(\dirname(__DIR__, 2) . '/src/Hook');
    }
}
