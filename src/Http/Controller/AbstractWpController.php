<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Controller;

use LogicException;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\WordPress\Http\Inertia\InertiaAdapter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Page-controller base for the WordPress adapter — the Inertia counterpart to
 * the REST-only {@see AbstractWpRestController}.
 *
 * Extends the framework {@see AbstractController} (so it inherits the full
 * ControllerInterface surface plus the redirect/flash/response
 * helpers) and adds what the framework base leaves to the host:
 *
 * - `render()` — delegates to the per-request {@see InertiaAdapter} resolved
 *   from the container, so a controller calls `$this->render('Component', $props)`
 *   instead of wiring Inertia by hand.
 *
 * It carries no access member: login and capability are decided by the
 * framework's access gate in the product's kernel, over `WpAuthenticator` and
 * `WpCapabilityChecker` (WP-001, WP-008).
 *
 * It deliberately carries NO Moodle-only concerns (sesskey, context objects,
 * page layout/heading/navbar). REST stays on its own base: the WP REST
 * lifecycle (register_rest_route + permission_callback over WP_REST_Request)
 * does not match the kernel request → handle() cycle, so the two bases do not
 * share an inheritance chain (see the adapter's first ADR).
 *
 * @api
 */
abstract class AbstractWpController extends AbstractController
{
    /**
     * The services this base reads, beside the framework base's: the Inertia
     * adapter, from the subscribed locator, never from the full container.
     *
     * @return array<string, string>
     */
    public static function getSubscribedServices(): array
    {
        return array_merge(parent::getSubscribedServices(), [
            InertiaAdapter::class => '?' . InertiaAdapter::class,
        ]);
    }

    /**
     * The page response of an Inertia component, built by the adapter of the
     * subscribed locator. It is returned, never emitted.
     *
     * @param array<string, mixed> $props
     */
    protected function render(string $component, array $props = []): Response
    {
        return $this->inertia()->render($component, $props);
    }

    private function inertia(): InertiaAdapter
    {
        $adapter = $this->container()->get(InertiaAdapter::class);

        if (!$adapter instanceof InertiaAdapter) {
            throw new LogicException(sprintf('No %s is subscribed for %s; cannot render a page.', InertiaAdapter::class, static::class));
        }

        return $adapter;
    }
}
