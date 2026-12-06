<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Owned\Zeta;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;

/**
 * The extension of the disabled ZetaModule: it defines `zeta.client` and is
 * never loaded.
 *
 * @internal
 */
final class ZetaExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        $container->register('zeta.client', ZetaClient::class);
    }

    public function getAlias(): string
    {
        return 'zeta';
    }
}
