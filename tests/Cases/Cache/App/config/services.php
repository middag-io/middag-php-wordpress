<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\Framework\Cache\CacheBindings;
use Middag\Framework\Tests\Cases\Cache\App\src\CaseClock;
use Middag\Framework\Tests\Cases\Cache\App\src\Store;
use Middag\WordPress\Cache\WpObjectCacheAdapter;
use Psr\Clock\ClockInterface;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;

return static function (ContainerConfigurator $container): void {
    $container->services()->set(ClockInterface::class, CaseClock::class);

    if (Store::$tags) {
        // A plugin that clears a list by its group puts the groups of Symfony over the pool of the library.
        $container->services()->set(CacheBindings::SERVICE_ID, TagAwareAdapter::class)
            ->args([inline_service(WpObjectCacheAdapter::class)->args(['proof']), null, 0])->public();
    }
};
