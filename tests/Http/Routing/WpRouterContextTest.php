<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Routing;

use Middag\WordPress\Http\Routing\WpRouter;
use Middag\WordPress\Http\WpRequestFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../stubs/wp-request-stubs.php';

/**
 * @internal
 */
#[CoversClass(WpRouter::class)]
final class WpRouterContextTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $saved = [];

    protected function setUp(): void
    {
        $this->saved = [
            'server' => $_SERVER,
            'options' => $GLOBALS['__wp_test_options'] ?? null,
            'did' => $GLOBALS['__wp_test_did_action'] ?? null,
        ];
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/wp-admin/admin.php', 'HTTP_HOST' => 'attacker.test'];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test:8443', 'siteurl' => 'https://example.test/wp'];
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->saved['server'];
        $GLOBALS['__wp_test_options'] = $this->saved['options'];
        $GLOBALS['__wp_test_did_action'] = $this->saved['did'];
    }

    #[Test]
    public function contextComesFromTheFactory(): void
    {
        $router = new WpRouter(requests: new WpRequestFactory());
        $router->initializeContext();

        $context = $router->getContext();

        self::assertSame('example.test', $context->getHost());
        self::assertSame('https', $context->getScheme());
        self::assertSame(8443, $context->getHttpsPort());
        self::assertSame('', $context->getBaseUrl());
    }
}
