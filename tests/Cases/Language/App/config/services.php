<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface;
use Middag\Framework\Tests\Cases\Language\App\src\ChosenZone;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

// The translator is the one that the library has for WordPress.
return static function (ContainerConfigurator $container): void {
    if (ChosenZone::$name !== null) {
        $container->services()->set(ChosenZone::class);
        $container->services()->alias(InputTimeZoneProviderInterface::class, ChosenZone::class);
    }
};
