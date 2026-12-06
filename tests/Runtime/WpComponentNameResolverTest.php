<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use Middag\Framework\Kernel\Contract\ComponentNameResolverInterface;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpComponentNameResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(WpComponentNameResolver::class)]
final class WpComponentNameResolverTest extends TestCase
{
    #[Test]
    public function returnsThePluginSlug(): void
    {
        $resolver = new WpComponentNameResolver(new WpComponentContext('my-plugin', '1.2.3', '/srv/my-plugin'));

        self::assertInstanceOf(ComponentNameResolverInterface::class, $resolver);
        self::assertSame('my-plugin', $resolver->nativeComponent());
    }

    #[Test]
    public function twoProductsResolveTheirOwnSlug(): void
    {
        $acme = new WpComponentNameResolver(new WpComponentContext('acme', '1.0.0'));
        $other = new WpComponentNameResolver(new WpComponentContext('other', '2.0.0'));

        self::assertSame('acme', $acme->nativeComponent());
        self::assertSame('other', $other->nativeComponent());
    }
}
