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

use Middag\Framework\Kernel\Facade\HookFacade;
use Middag\WordPress\Runtime\WpPluginOptions;

/**
 * A plugin that hands the framework's HookFacade itself, with no subclass in
 * its own slot.
 */
final class BareHookFacadeKernel extends FixturePluginKernel
{
    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(pluginFile: self::PLUGIN_FILE, componentName: 'barehook', tablePrefix: 'barehook_');
    }

    protected static function hookFacade(): string
    {
        return HookFacade::class;
    }
}
