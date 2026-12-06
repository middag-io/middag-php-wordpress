<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http;

use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Tests\Http\Routing\FrontEntryTestCase;
use Middag\WordPress\Tests\Runtime\Fixture\Front\OrdersController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * WP-008 rules 6 and 22: a route that is public by `#[Auth(login: false)]`
 * is not exempt from CSRF. An anonymous POST to it needs the nonce of the
 * logged-out visitor from a page of the site, unless the route declares
 * `#[Csrf(disabled: true)]` too, as a webhook does.
 *
 * @internal
 */
#[CoversClass(PublicRouteRegistrar::class)]
final class PublicRouteCsrfTest extends FrontEntryTestCase
{
    #[Test]
    public function aPublicPostNeedsTheNonceOrTheOptOut(): void
    {
        $json = ['HTTP_ACCEPT' => 'application/json'];

        $this->boot();
        $this->request('/hello/submit', 'POST', [], [], $json);
        $this->templateRedirect();
        self::assertSame(403, $this->emitter()->status);
        self::assertStringContainsString('csrf_token_mismatch', $this->emitter()->body);

        $this->resetProduct();
        $this->boot();
        $this->request('/hello/submit', 'POST', [], ['_wpnonce' => 'forged'], ['HTTP_ORIGIN' => 'https://example.test', ...$json]);
        $this->templateRedirect();
        self::assertSame(403, $this->emitter()->status);

        // A valid nonce from another origin is refused too.
        $this->resetProduct();
        $this->boot();
        $this->request('/hello/submit', 'POST', [], ['_wpnonce' => $this->nonce()], ['HTTP_ORIGIN' => 'https://evil.example', ...$json]);
        $this->templateRedirect();
        self::assertSame(403, $this->emitter()->status);
        self::assertSame([], OrdersController::$ran);

        $this->resetProduct();
        $this->boot();
        $this->request('/hello/submit', 'POST', [], ['_wpnonce' => $this->nonce()], ['HTTP_ORIGIN' => 'https://example.test', ...$json]);
        $this->templateRedirect();
        self::assertSame(204, $this->emitter()->status);

        // The webhook opted out of CSRF: no nonce, any origin.
        $this->resetProduct();
        $this->boot();
        $this->request('/hooks/github', 'POST', [], [], ['HTTP_ORIGIN' => 'https://github.example', ...$json]);
        $this->templateRedirect();
        self::assertSame(204, $this->emitter()->status);

        self::assertSame(['submit', 'webhook'], OrdersController::$ran);
    }
}
