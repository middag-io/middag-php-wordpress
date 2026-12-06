<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture\Admin;

use Middag\WordPress\Admin\AdminPageFallbackInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The product's fallback page, aliased to the interface in the product's
 * `services()`.
 *
 * @internal
 */
final class PageFallback implements AdminPageFallbackInterface
{
    /** @var list<array{0: string, 1: string}> page slug and path of each call */
    public static array $calls = [];

    public function render(string $pageSlug, string $path, Request $request): Response
    {
        self::$calls[] = [$pageSlug, $path];

        return new Response('<p>fallback</p>');
    }
}
