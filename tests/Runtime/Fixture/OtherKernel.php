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

use Middag\Framework\Kernel\Contract\HostEventBridgeInterface;
use Middag\WordPress\Runtime\WpProductOptions;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Second product of the two-product fixtures.
 *
 * @internal
 */
final class OtherKernel extends FixtureProductKernel
{
    protected static function product(): WpProductOptions
    {
        return new WpProductOptions(pluginFile: self::PLUGIN_FILE, componentName: 'other', tablePrefix: 'other_');
    }

    protected static function facadeBase(): string
    {
        return OtherFacade::class;
    }

    protected static function hookFacade(): string
    {
        return OtherHookFacade::class;
    }

    protected static function modelBase(): string
    {
        return OtherModel::class;
    }

    protected static function moduleDirectories(): array
    {
        return [[__DIR__ . '/modules/other', 'Middag\WordPress\Tests\Fixture\Other\\']];
    }

    protected static function hostEntries(): array
    {
        return [AcmeKernel::MARKER, HostEventBridgeInterface::class];
    }

    protected static function services(ContainerBuilder $builder): void
    {
        $builder->register(AcmeKernel::MARKER, stdClass::class)->setProperty('product', 'other');
    }
}
