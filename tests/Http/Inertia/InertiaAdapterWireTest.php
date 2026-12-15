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

use Middag\Framework\Http\Inertia\InertiaAdapter as FrameworkInertia;
use Middag\WordPress\Http\Inertia\InertiaAdapter;
use Middag\WordPress\Runtime\WpComponentContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * P0-LIB-B: proves the WordPress adapter now delegates the Inertia v3 wire to
 * the framework instead of hand-rolling a v1-subset. Exercising deferred props,
 * merge props and asset-version skew through the public {@see
 * InertiaAdapter::render()} path shows the framework
 * {@see InertiaResponse} is the single source of
 * the protocol — behaviour the previous standalone adapter did not have.
 *
 * @internal
 */
#[CoversClass(InertiaAdapter::class)]
final class InertiaAdapterWireTest extends TestCase
{
    use InertiaHarness;

    #[Test]
    public function deferredPropsAreAnnouncedAndWithheldOnTheInitialVisit(): void
    {
        $page = $this->renderToPage('Dashboard', [
            'stats' => FrameworkInertia::defer(static fn (): array => [1, 2, 3], 'metrics'),
        ]);

        self::assertArrayNotHasKey('stats', $page['props']);
        self::assertSame(['metrics' => ['stats']], $page['deferredProps'] ?? null);
    }

    #[Test]
    public function mergePropsAreResolvedAndFlaggedForClientSideMerge(): void
    {
        $page = $this->renderToPage('Feed', [
            'items' => FrameworkInertia::merge([1, 2]),
        ]);

        self::assertSame([1, 2], $page['props']['items']);
        self::assertSame(['items'], $page['mergeProps'] ?? null);
    }

    #[Test]
    public function assetVersionSkewOnAGetVisitReturns409WithLocation(): void
    {
        $response = $this->serve(new WpComponentContext('middag', '5.0.0'), ['X-Inertia' => 'true', 'X-Inertia-Version' => 'stale-hash'])
            ->render('Dashboard', ['greeting' => 'hello']);

        self::assertSame(409, $response->getStatusCode());
        self::assertTrue($response->headers->has('X-Inertia-Location'));
    }

    #[Test]
    public function eachComponentCarriesItsOwnAssetVersion(): void
    {
        // The framework prefixes the build with the page contract version
        // (`{contract}.{build}`); the build part is the component's own.
        self::assertStringEndsWith('1.0.0', self::page($this->serve(new WpComponentContext('plugin-a', '1.0.0'), ['X-Inertia' => 'true'])->render('A'))['version']);
        self::assertStringEndsWith('2.0.0', self::page($this->serve(new WpComponentContext('plugin-b', '2.0.0'), ['X-Inertia' => 'true'])->render('B'))['version']);
    }

    /**
     * @param array<string, mixed> $props
     *
     * @return array<string, mixed>
     */
    private function renderToPage(string $component, array $props): array
    {
        return self::page($this->serve(new WpComponentContext('middag', '5.0.0'), ['X-Inertia' => 'true'])->render($component, $props));
    }
}
