<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Consumer\Fixture;

use Middag\WordPress\Admin\AdminPageFallbackInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page a plugin shows for an admin path no route matches, as the
 * consumers' shells render their app there.
 *
 * @internal
 */
final class ConsumerFallback implements AdminPageFallbackInterface
{
    public function render(string $pageSlug, string $path, Request $request): Response
    {
        return new Response(sprintf('<div id="consumer-it-app" data-page="%s" data-path="%s"></div>', esc_attr($pageSlug), esc_attr($path)));
    }
}
