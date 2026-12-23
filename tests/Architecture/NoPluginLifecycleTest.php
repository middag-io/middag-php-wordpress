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
 * `WpKernel::activate()`, `deactivate()` and `uninstall()` replace the old
 * lifecycle registrar: it is not part of the package.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoPluginLifecycleTest extends TestCase
{
    #[Test]
    public function pluginLifecycleDoesNotExist(): void
    {
        self::assertFalse(class_exists('Middag\WordPress\Runtime\PluginLifecycle'));
        self::assertFileDoesNotExist(\dirname(__DIR__, 2) . '/src/Runtime/PluginLifecycle.php');
    }
}
