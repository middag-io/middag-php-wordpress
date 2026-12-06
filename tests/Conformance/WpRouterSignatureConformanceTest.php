<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Conformance;

use Middag\Framework\Http\Routing\Conformance\RouterSignatureConformanceTestCase;
use Middag\WordPress\Http\Routing\WpRouter;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * @internal
 */
#[CoversClass(WpRouter::class)]
final class WpRouterSignatureConformanceTest extends RouterSignatureConformanceTestCase
{
    protected function createRouter(): UrlGeneratorInterface
    {
        return new WpRouter();
    }
}
