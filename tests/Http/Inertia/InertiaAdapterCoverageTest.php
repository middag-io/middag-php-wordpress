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

use Middag\Framework\Http\Inertia\SharedPropsProviderInterface;
use Middag\WordPress\Http\Inertia\InertiaAdapter;
use Middag\WordPress\Runtime\WpComponentContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;


/**
 * Covers the non-terminating (first-visit) render path and the static request
 * detection helper. Partial-reload / prop-resolution semantics now live in the
 * framework wire the adapter delegates to and are exercised end-to-end through
 * {@see InertiaAdapterEmitterTest} and {@see InertiaAdapterWireTest}.
 *
 * The adapter is instance-scoped: each test builds one from a
 * {@see WpComponentContext} (component `middag`, so the mount id resolves to
 * `middag-app`) instead of touching process-wide static state.
 *
 * @internal
 */
#[CoversClass(InertiaAdapter::class)]
final class InertiaAdapterCoverageTest extends TestCase
{
    use InertiaHarness;

    #[Test]
    public function renderResolvesClosurePropsAndForwardsCanonicalContractVerbatim(): void
    {
        $html = (string) $this->serve(new WpComponentContext('middag', '5.0.0'))->render('Page', [
            'lazy' => static fn (): string => 'lazy-value',
            'contract' => ['shell' => 'product', 'layout' => ['regions' => []]],
        ])->getContent();

        self::assertStringContainsString('lazy-value', $html);
        self::assertStringContainsString('product', $html);
    }

    #[Test]
    public function renderDoesNotSilentlyNormalizeALegacyContract(): void
    {
        $html = (string) $this->serve(new WpComponentContext('middag', '5.0.0'))->render('Page', [
            'contract' => [
                'shell' => 'admin',
                'layout' => [
                    'regions' => [
                        'main' => [
                            [
                                'type' => 'dense_table',
                                'data' => [
                                    'columns' => [
                                        ['key' => 'state', 'type' => 'badge', 'badgeVariants' => ['on' => 'success']],
                                    ],
                                    'pagination' => ['currentPage' => 1, 'pages' => 4],
                                    'emptyMessage' => 'Empty',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ])->getContent();

        self::assertStringContainsString('admin', $html);
        self::assertStringContainsString('badgeVariants', $html);
        self::assertStringContainsString('currentPage', $html);
        self::assertStringContainsString('emptyMessage', $html);
        self::assertStringNotContainsString('product', $html);
        self::assertStringNotContainsString('statusMap', $html);
        self::assertStringNotContainsString('emptyState', $html);
    }

    #[Test]
    public function aSharedPropsProviderOfTheProductReachesThePage(): void
    {
        $provider = new class implements SharedPropsProviderInterface {
            public function provide(Request $request): array
            {
                return ['shared' => 'S'];
            }
        };

        $page = self::page($this->serve(new WpComponentContext('middag', '5.0.0'), ['X-Inertia' => 'true'], providers: ['acme.props' => $provider])->render('Page'));

        self::assertSame('S', $page['props']['shared']);
    }
}
