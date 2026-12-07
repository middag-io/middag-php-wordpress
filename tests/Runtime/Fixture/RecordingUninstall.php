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

use Middag\WordPress\Runtime\Contract\PluginUninstallInterface;
use RuntimeException;

/**
 * A plugin's uninstall entry that counts its runs, or throws as a broken one.
 *
 * @internal
 */
final class RecordingUninstall implements PluginUninstallInterface
{
    public static int $runs = 0;

    public static bool $fail = false;

    public function uninstall(): void
    {
        ++self::$runs;
        LifecycleKernel::$sites[] = 'entry@' . (\function_exists('get_current_blog_id') ? get_current_blog_id() : 1);

        if (self::$fail) {
            throw new RuntimeException('The plugin table could not be dropped.');
        }
    }
}
