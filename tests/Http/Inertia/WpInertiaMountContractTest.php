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

use Closure;
use Middag\WordPress\Http\Inertia\WpInertiaConfiguration;
use Middag\WordPress\Runtime\WpComponentContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The root contract of the client library on the Inertia mount element
 * (middag-io/middag-react#252): the stable class the library's CSS is scoped
 * to, plus the per-plugin scope that keeps two plugins on one page apart.
 *
 * @internal
 */
#[CoversClass(WpInertiaConfiguration::class)]
final class WpInertiaMountContractTest extends TestCase
{
    #[Test]
    public function theMountElementCarriesTheRootClassTheScopeAndTheId(): void
    {
        $html = $this->mount('acme', '{"component":"Items"}');

        self::assertStringContainsString('class="middag-root"', $html, 'the scoped rules of the library match nothing without it');
        self::assertStringContainsString('data-middag-scope="acme"', $html);
        self::assertStringContainsString('id="acme-app"', $html);
        self::assertStringContainsString('data-page="', $html);
    }

    #[Test]
    public function theScopeIsTheComponentSoTwoPluginsDoNotShareIt(): void
    {
        self::assertStringContainsString('data-middag-scope="acme"', $this->mount('acme', '{}'));
        self::assertStringContainsString('data-middag-scope="other"', $this->mount('other', '{}'));

        // The class is the library's own and is the same for both; only the
        // scope tells them apart.
        self::assertStringContainsString('class="middag-root"', $this->mount('other', '{}'));
    }

    #[Test]
    public function theScopeAndThePageAreEscaped(): void
    {
        $html = $this->mount('acme', '{"q":"<script>&\'"}');

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
    }

    #[Test]
    public function theRootClassIsAConstantAndNotRepeated(): void
    {
        self::assertSame('middag-root', WpInertiaConfiguration::ROOT_CLASS);
        self::assertStringContainsString('class="' . WpInertiaConfiguration::ROOT_CLASS . '"', $this->mount('acme', '{}'));
    }

    private function mount(string $component, string $json): string
    {
        $configuration = WpInertiaConfiguration::create(new WpComponentContext($component, '1.0.0'));
        $bootstrap = $configuration->htmlBootstrap;

        self::assertInstanceOf(Closure::class, $bootstrap);

        return (string) $bootstrap([], $json, 'data-page', new Request())->getContent();
    }
}
