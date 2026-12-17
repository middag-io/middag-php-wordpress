<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Inertia;

use Middag\WordPress\Http\Inertia\InertiaAdapter;
use Middag\WordPress\Runtime\WpComponentContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-04 output-boundary coverage: on a first (non-Inertia) visit the adapter
 * writes the framework's page payload into the `data-page` attribute of the
 * component-namespaced mount node (`middag-app` for the `middag` component),
 * escaped exactly once through the Escape seam — no double-escaping of the
 * framework's internal JSON, no live `<script>` breakout.
 *
 * Driven through the public {@see InertiaAdapter::render()} full-visit path via a
 * {@see RecordingEmitter} so the assertion exercises the real HTML shell the
 * framework wire hands back, not a private helper.
 *
 * @internal
 */
#[CoversClass(InertiaAdapter::class)]
final class InertiaAdapterRenderEscapeTest extends TestCase
{
    use InertiaHarness;

    #[Test]
    public function renderEmitsThePagePayloadEscapedInTheDataPageAttribute(): void
    {
        $html = $this->render('Dashboard', ['title' => '<script>alert(1)</script>']);

        // The mount element carries the root contract of the client library
        // before the payload: the class its CSS is scoped to and the scope.
        self::assertStringStartsWith('<div id="middag-app" class="middag-root" data-middag-scope="middag" data-page="', $html);
        self::assertStringEndsWith('"></div>', $html);
        self::assertStringNotContainsString('<script>', $html);
    }

    #[Test]
    public function dataPageAttributeIsEscapedExactlyOnce(): void
    {
        $html = $this->render('X', ['q' => 'a&b"c']);

        self::assertStringContainsString('data-page="', $html);
        self::assertStringNotContainsString('&amp;amp;', $html, 'data-page must be escaped exactly once');
    }

    /**
     * @param array<string, mixed> $props
     */
    private function render(string $component, array $props): string
    {
        return (string) $this->serve(new WpComponentContext('middag', '5.0.0'))->render($component, $props)->getContent();
    }
}
