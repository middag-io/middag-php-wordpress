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
use Middag\WordPress\Tests\Fixture\Acme\GreeterConsumer;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * First product of the two-product fixtures.
 *
 * @internal
 */
final class AcmeKernel extends FixtureProductKernel
{
    public const string MARKER = 'fixture.marker';

    /** Hooks wire() adds, counted per process by the tests. */
    public static int $wireCount = 0;

    protected static function product(): WpProductOptions
    {
        return new WpProductOptions(pluginFile: self::PLUGIN_FILE, componentName: 'acme', tablePrefix: 'acme_');
    }

    protected static function facadeBase(): string
    {
        return AcmeFacade::class;
    }

    protected static function hookFacade(): string
    {
        return AcmeHookFacade::class;
    }

    protected static function modelBase(): string
    {
        return AcmeModel::class;
    }

    protected static function moduleDirectories(): array
    {
        return [[__DIR__ . '/modules/acme', 'Middag\WordPress\Tests\Fixture\Acme\\']];
    }

    protected static function hostEntries(): array
    {
        return [self::MARKER, GreeterConsumer::class, HostEventBridgeInterface::class];
    }

    protected static function services(ContainerBuilder $builder): void
    {
        $builder->register(self::MARKER, stdClass::class)->setProperty('product', 'acme');
    }

    protected function wire(): void
    {
        ++self::$wireCount;
        $this->on('init', static function (): void {});
    }
}
