<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Inertia;

use Middag\Framework\Http\Inertia\InertiaConfiguration;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\WordPress\Support\EscapeSupport;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The product's Inertia configuration (WP-011, "Inertia has one writer").
 *
 * `WpBootstrap::configure()` binds `InertiaConfiguration` to {@see create()}
 * as a runtime factory, so the dumped container holds the call and never a
 * closure. The framework's `InertiaRequestListener` writes it on the main
 * request the product's kernel serves: the asset version of the component,
 * the mount id `<component>-app` and the wp-admin HTML shell.
 *
 * @internal
 */
final class WpInertiaConfiguration
{
    private function __construct() {}

    public static function create(HostComponentContextInterface $component): InertiaConfiguration
    {
        $mountId = self::mountIdOf($component);

        return new InertiaConfiguration(
            version: $component->assetVersion(),
            htmlBootstrap: static fn (array $page, string $json, string $attribute, Request $request): Response => new Response(
                '<div id="' . EscapeSupport::attr($mountId) . '" data-page="' . EscapeSupport::attr($json) . '"></div>',
            ),
            appId: $mountId,
        );
    }

    /**
     * The DOM id the SPA mounts on: `<component>-app`.
     */
    public static function mountIdOf(HostComponentContextInterface $component): string
    {
        return $component->componentName() . '-app';
    }
}
