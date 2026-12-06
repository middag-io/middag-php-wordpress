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
 * @internal
 */
#[CoversClass(InertiaAdapter::class)]
final class InertiaAdapterEnqueueTest extends TestCase
{
    use InertiaHarness;

    protected function setUp(): void
    {
        $GLOBALS['__wp_test_enqueued_scripts'] = [];
        $GLOBALS['__wp_test_enqueued_styles'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_enqueued_scripts'], $GLOBALS['__wp_test_enqueued_styles']);
    }

    #[Test]
    public function enqueuesScriptAndStyleCacheBustedByTheComponentAssetVersion(): void
    {
        // Sentinel version distinct from any hard-coded default so the assertion
        // proves the version is SOURCED FROM the injected component context.
        $adapter = $this->serve(new WpComponentContext('my-plugin', 'sentinel-7.7.7'));

        $adapter->enqueueAssets(
            'middag-app',
            'https://example.test/wp-content/plugins/my/build/app.js',
            'https://example.test/wp-content/plugins/my/build/app.css',
            ['wp-element'],
        );

        $script = $GLOBALS['__wp_test_enqueued_scripts']['middag-app'] ?? null;
        self::assertNotNull($script, 'the script bundle was not enqueued');
        self::assertSame('https://example.test/wp-content/plugins/my/build/app.js', $script['src']);
        self::assertSame(['wp-element'], $script['deps']);
        self::assertTrue($script['args'], 'the bundle must load in the footer');
        self::assertSame('sentinel-7.7.7', $script['ver']);

        $style = $GLOBALS['__wp_test_enqueued_styles']['middag-app'] ?? null;
        self::assertNotNull($style, 'the stylesheet was not enqueued');
        self::assertSame('https://example.test/wp-content/plugins/my/build/app.css', $style['src']);
        self::assertSame('sentinel-7.7.7', $style['ver']);
    }

    #[Test]
    public function skipsTheStylesheetWhenNoStyleUrlIsGiven(): void
    {
        $adapter = $this->serve(new WpComponentContext('my-plugin', '1.0.0'));

        $adapter->enqueueAssets('middag-app', 'https://example.test/app.js');

        self::assertArrayHasKey('middag-app', $GLOBALS['__wp_test_enqueued_scripts']);
        self::assertArrayNotHasKey('middag-app', $GLOBALS['__wp_test_enqueued_styles']);
    }
}
