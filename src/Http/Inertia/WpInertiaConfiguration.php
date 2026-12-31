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
 * The plugin's Inertia configuration (WP-011, "Inertia has one writer").
 *
 * `WpBootstrap::configure()` binds `InertiaConfiguration` to {@see create()}
 * as a runtime factory, so the dumped container holds the call and never a
 * closure. The framework's `InertiaRequestListener` writes it on the main
 * request the plugin's kernel serves: the asset version of the component,
 * the mount id `<component>-app` and the wp-admin HTML shell.
 *
 * The mount element carries three things: the id, which is per component and
 * is what the SPA mounts on; {@see ROOT_CLASS}, which is what the client
 * library's CSS is scoped to; and `data-middag-scope`, the component name,
 * which is the scope of that CSS, of the theme tokens and of the portal
 * container, so two plugins on one page never share them.
 *
 * The page goes in a `<script type="application/json">` element beside it, whose
 * `data-page` is the same id: that is where the client of Inertia reads it.
 *
 * @internal
 */
final class WpInertiaConfiguration
{
    /**
     * The root class of the client library, the stable half of its scoping
     * contract (middag-io/middag-react#252). The library scopes every rule it
     * ships to `.middag-root[data-middag-scope="<scope>"]`, so a mount element
     * without this class matches none of them. It is the library's own class
     * name, not a plugin default: it is the same for every plugin, and the
     * `data-middag-scope` attribute next to it is what tells two plugins on one
     * page apart.
     */
    public const string ROOT_CLASS = 'middag-root';

    private function __construct() {}

    public static function create(HostComponentContextInterface $component): InertiaConfiguration
    {
        $mountId = self::mountIdOf($component);
        $scope = $component->componentName();

        return new InertiaConfiguration(
            version: $component->assetVersion(),
            htmlBootstrap: static fn (array $page, string $json, string $attribute, Request $request): Response => new Response(
                '<div id="' . EscapeSupport::attr($mountId)
                . '" class="' . self::ROOT_CLASS
                . '" data-middag-scope="' . EscapeSupport::attr($scope) . '"></div>'
                // The framework writes `<`, `>`, `&` and the quotes of the JSON as \u escapes, so no value ends the element.
                . '<script type="application/json" data-page="' . EscapeSupport::attr($mountId) . '">' . $json . '</script>',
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
