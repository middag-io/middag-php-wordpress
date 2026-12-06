<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Runtime;

use Middag\Framework\Kernel\Contract\ComponentNameResolverInterface;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;

/**
 * The native component of a WordPress plugin: its slug (WP-006).
 *
 * The slug is `componentName()` of the plugin's own context, so each product
 * answers its own name and two plugins on one site never share one.
 * `WpBootstrap::configure()` binds it for `ComponentNameResolverInterface`
 * over the product's `HostComponentContextInterface`. The framework does not
 * call the port itself; a host adapter or a custom boot failure policy reads it
 * to tell the classes of the running plugin from those of third-party modules.
 *
 * @experimental it implements `ComponentNameResolverInterface`, which is experimental in the framework
 */
final readonly class WpComponentNameResolver implements ComponentNameResolverInterface
{
    /**
     * @param HostComponentContextInterface $component the context of the plugin that owns the running boot cycle
     */
    public function __construct(
        private HostComponentContextInterface $component,
    ) {}

    /**
     * The plugin slug, the component name of the plugin's own context.
     */
    public function nativeComponent(): string
    {
        return $this->component->componentName();
    }
}
