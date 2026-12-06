<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Session\Fixture;

use Middag\Framework\Http\HttpKernelFactory;
use Middag\WordPress\Http\Routing\RestRouteAttributeRegistrar;
use Middag\WordPress\Http\Routing\WpRouter;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpProductOptions;
use Middag\WordPress\Security\WpCapabilityMap;
use Middag\WordPress\Tests\Integration\Http\Session\Fixture\Pages\PagesController;
use Middag\WordPress\Tests\Integration\Http\Session\Fixture\Pages\StateController;
use Middag\WordPress\Tests\Runtime\Fixture\FixtureProductKernel;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * A product of the session suite: its pages run through its own HTTP kernel
 * from {@see SessionPageEntry}, its REST route through the REST entry. Two
 * subclasses are two plugins on one site.
 */
abstract class SessionKernel extends FixtureProductKernel
{
    public const string COMPONENT = '';

    /**
     * The plugin's own capability that its REST route asks for.
     */
    public static function capability(): string
    {
        return str_replace('-', '_', static::COMPONENT) . '_view';
    }

    protected static function product(): WpProductOptions
    {
        return new WpProductOptions(
            pluginFile: self::PLUGIN_FILE,
            componentName: static::COMPONENT,
            tablePrefix: str_replace('-', '_', static::COMPONENT) . '_',
            capabilities: new WpCapabilityMap(['session.view' => static::capability()], [static::capability()]),
        );
    }

    protected static function moduleDirectories(): array
    {
        return [[__DIR__, 'Middag\WordPress\Tests\Integration\Http\Session\Fixture\Pages\\', 'sourceDirectory' => 'Pages']];
    }

    protected static function hostEntries(): array
    {
        return [SessionPageHandler::class];
    }

    protected static function services(ContainerBuilder $builder): void
    {
        $builder->getDefinition(StateController::class)->addTag(WpBootstrap::REST_CONTROLLER_TAG);
        $builder->register(SessionPageHandler::class, SessionPageHandler::class)
            ->setArguments([new Reference(HttpKernelFactory::KERNEL_ID), new Reference(WpRequestFactory::class)]);
    }

    protected function wire(): void
    {
        $this->on('rest_api_init', static function (): void {
            $registrar = self::get(RestRouteAttributeRegistrar::class);

            if ($registrar instanceof RestRouteAttributeRegistrar) {
                $registrar->addController(StateController::class);
                $registrar->register();
            }
        });
        $this->on('wp_loaded', static function (): void {
            $router = self::get(WpRouter::class);

            if ($router instanceof WpRouter) {
                $router->scanAnnotations(self::container(), PagesController::class);
            }
        }, 1);
    }
}
