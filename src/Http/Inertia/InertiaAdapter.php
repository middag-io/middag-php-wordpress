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

use LogicException;
use Middag\Framework\Http\Inertia\InertiaFactory;
use Middag\Framework\Http\Inertia\InertiaRequestListener;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\WordPress\Support\AssetSupport;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

/**
 * Builds Inertia responses for the product's pages (WP-001, WP-011).
 *
 * The protocol (prop resolution, partial reloads, deferred and merge props,
 * asset-version skew) is the framework's {@see InertiaFactory}. The Inertia
 * state it reads is written by one writer only, the framework's
 * {@see InertiaRequestListener}, on the main request the product's kernel
 * serves, with the product's configuration ({@see WpInertiaConfiguration}).
 * This class builds responses and never emits, exits or redirects; it refuses
 * a request the listener did not record (a sub-request, another product's
 * request), so a guest product never renders into another product's page.
 *
 * Shared props are `SharedPropsProviderInterface` services of the product
 * (tag `middag.inertia.shared_props`); the CSRF token reaches the page as the
 * framework's `csrfToken` prop (WP-004, rule 12).
 *
 * @api
 */
final readonly class InertiaAdapter
{
    public function __construct(
        private HostComponentContextInterface $context,
        private RequestStack $requests,
        private InertiaRequestListener $listener,
    ) {}

    /**
     * The page response of `$component`: the HTML shell on a first visit, the
     * JSON page on an Inertia visit.
     *
     * @param array<string, mixed> $props
     *
     * @throws LogicException for a request the Inertia listener did not record
     */
    public function render(string $component, array $props = []): Response
    {
        return InertiaFactory::render($component, $props, $this->recordedRequest())->toResponse();
    }

    /**
     * An external visit: 409 with `X-Inertia-Location` on an Inertia visit, a
     * 302 redirect otherwise.
     */
    public function location(string $url): Response
    {
        $request = $this->requests->getCurrentRequest();

        if ($request instanceof Request && $request->headers->get('X-Inertia') === 'true') {
            return new Response('', Response::HTTP_CONFLICT, ['X-Inertia-Location' => $url]);
        }

        return new RedirectResponse($url);
    }

    /**
     * Whether the current request is an Inertia XHR. Pure: takes the server
     * array read once at the boundary.
     *
     * @param array<string, mixed> $server
     */
    public static function isInertiaRequest(array $server): bool
    {
        return isset($server['HTTP_X_INERTIA']) && $server['HTTP_X_INERTIA'] === 'true';
    }

    /**
     * Register and enqueue the SPA bundle (and optional stylesheet) for this
     * component, cache-busted by the component's asset version. Call it from
     * the host's `admin_enqueue_scripts` or `wp_enqueue_scripts` hook.
     *
     * @param list<string> $scriptDeps
     */
    public function enqueueAssets(
        string $handle,
        string $scriptSrc,
        ?string $styleSrc = null,
        array $scriptDeps = [],
    ): void {
        $version = $this->context->assetVersion();

        AssetSupport::enqueueScript($handle, $scriptSrc, $scriptDeps, $version, true);

        if ($styleSrc !== null) {
            AssetSupport::enqueueStyle($handle, $styleSrc, [], $version);
        }
    }

    /**
     * The DOM id the SPA mounts on, namespaced by the component so two plugins
     * never collide on one node.
     */
    public function mountId(): string
    {
        return WpInertiaConfiguration::mountIdOf($this->context);
    }

    private function recordedRequest(): Request
    {
        $request = $this->requests->getCurrentRequest();

        if (!$request instanceof Request || !$this->listener->isRecorded($request)) {
            throw new LogicException(sprintf(
                'The product "%s" renders an Inertia page only for the main request its kernel serves; this request is a sub-request or another product\'s.',
                $this->context->componentName(),
            ));
        }

        return $request;
    }
}
