<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Ordered;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;

/**
 * The extension of the disabled DeltaModule: it defines `delta.client`,
 * which DeltaHooks needs, and is never loaded.
 *
 * @internal
 */
final class DeltaExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        $container->register('delta.client', DeltaClient::class);
    }

    public function getAlias(): string
    {
        return 'delta';
    }
}
