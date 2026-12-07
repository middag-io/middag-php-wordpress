<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Client;

use Closure;
use Middag\Framework\Http\Client\Conformance\HttpClientDecoratorConformanceTestCase;
use Middag\Framework\Http\Client\GuardedHttpClient;
use Middag\WordPress\Http\Client\WpDestinationGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The HTTP decorator kit (FW-024) over the framework's GuardedHttpClient with
 * the WordPress destination guard, its DNS seam a table the kit controls
 * (WP-012 rule 21). The WordPress steps run on the stubs here; the same guard
 * is proved on a real WordPress by the tests of tests/Integration/Http/Client.
 *
 * @internal
 */
#[CoversClass(WpDestinationGuard::class)]
final class WpHttpClientDecoratorConformanceTest extends HttpClientDecoratorConformanceTestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['__middag_test_wp_filters'], $GLOBALS['__wp_test_block_request']);
    }

    protected function createDecoratedClient(HttpClientInterface $inner, Closure $resolve): HttpClientInterface
    {
        return new GuardedHttpClient($inner, new WpDestinationGuard($resolve));
    }

    protected function createProxiedClient(HttpClientInterface $inner, Closure $resolve, string $proxyIp): HttpClientInterface
    {
        $proxy = 'http://' . $proxyIp . ':3128';

        return (new GuardedHttpClient($inner, new WpDestinationGuard($resolve, $proxy)))->withOptions(['proxy' => $proxy]);
    }
}
