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

use Middag\Framework\Bus\Attribute\RecurringCommand;
use Middag\Framework\Bus\DependencyInjection\RecurringCommandPass;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Tests\Bus\Fixture\Recurring\PruneCommand;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A plugin that declares a recurring command on a cron expression, which
 * only Action Scheduler runs.
 *
 * @internal
 */
final class CronPluginKernel extends FixturePluginKernel
{
    protected static function plugin(): WpPluginOptions
    {
        return new WpPluginOptions(pluginFile: self::PLUGIN_FILE, componentName: 'cronprod', tablePrefix: 'cronprod_');
    }

    protected static function services(ContainerBuilder $builder): void
    {
        $builder->register(PruneCommand::class, PruneCommand::class)
            ->addResourceTag(RecurringCommandPass::TAG, get_object_vars(new RecurringCommand(cron: '0 3 * * *')));
    }
}
