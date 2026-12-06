<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http;

use Closure;
use Middag\Framework\Http\Contract\CapabilityDefinitionInterface;
use Middag\WordPress\Http\CapabilityDefinitionLocator;
use Middag\WordPress\Http\Contract\RequestAuthenticatorInterface;
use Middag\WordPress\Http\WpRestKernel;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * Builds a {@see WpRestKernel} over test locators, standing in for the
 * locators the compiled container passes.
 *
 * By default the locators hold every concrete test class of the
 * `Middag\WordPress\Tests\Http` namespace that has no required constructor
 * argument, as discovery would register them. `$services` adds or replaces
 * entries by id; `$only` restricts the locators to the given entries.
 *
 * @internal
 */
final class RestKernelFixture
{
    /**
     * @param array<string, object> $services
     */
    public static function kernel(
        RequestAuthenticatorInterface $authenticator,
        array $services = [],
        LoggerInterface $logger = new NullLogger(),
        bool $only = false,
    ): WpRestKernel {
        $pool = $only ? $services : [...self::declared(), ...$services];
        $locator = self::locator($pool);
        $definitions = self::locator(array_filter(
            $pool,
            static fn (object $service, string $id): bool => is_a($id, CapabilityDefinitionInterface::class, true),
            ARRAY_FILTER_USE_BOTH,
        ));

        return new WpRestKernel($authenticator, $locator, $locator, new CapabilityDefinitionLocator($definitions), $logger);
    }

    /**
     * @param array<string, Closure|object> $services
     *
     * @return ServiceLocator<mixed>
     */
    public static function locator(array $services): ServiceLocator
    {
        $factories = [];

        foreach ($services as $id => $service) {
            $factories[$id] = $service instanceof Closure ? $service : static fn (): object => $service;
        }

        return new ServiceLocator($factories);
    }

    /**
     * @return array<string, Closure>
     */
    private static function declared(): array
    {
        $services = [];

        foreach (get_declared_classes() as $class) {
            if (!str_starts_with($class, __NAMESPACE__ . '\\')) {
                continue;
            }

            $reflection = new ReflectionClass($class);
            $constructor = $reflection->getConstructor();

            if (!$reflection->isInstantiable() || ($constructor instanceof ReflectionMethod && $constructor->getNumberOfRequiredParameters() > 0)) {
                continue;
            }

            $services[$class] = static fn (): object => $reflection->newInstance();
        }

        return $services;
    }
}
