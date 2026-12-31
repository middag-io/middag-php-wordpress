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
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-04 output-boundary coverage: on a first (non-Inertia) visit the adapter
 * writes the framework's page payload into the `<script>` element beside the
 * component-namespaced mount node (`middag-app` for the `middag` component):
 * no value ends the element, and what the client reads is what was given.
 *
 * Driven through the public {@see InertiaAdapter::render()} full-visit path via a
 * {@see RecordingEmitter} so the assertion exercises the real HTML shell the
 * framework wire hands back, not a private helper.
 *
 * @internal
 */
final class InertiaAdapterRenderEscapeTest extends TestCase
{
    use InertiaHarness;

    #[Test]
    public function thePageIsReadBackWholeAndNoValueLeavesTheElement(): void
    {
        $title = '</script><script>alert("1")</script> <!-- a&b \'c\' &quot; -->';
        $html = $this->render('Dashboard', ['title' => $title]);

        self::assertSame(1, preg_match('~^<div id="middag-app" class="middag-root" data-middag-scope="middag"></div><script type="application/json" data-page="middag-app">([^<>&\']*)</script>$~D', $html, $match), $html);

        $page = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Dashboard', $page['component']);
        self::assertSame($title, $page['props']['title']);
    }

    /**
     * @param array<string, mixed> $props
     */
    private function render(string $component, array $props): string
    {
        return (string) $this->serve(new WpComponentContext('middag', '5.0.0'))->render($component, $props)->getContent();
    }
}
