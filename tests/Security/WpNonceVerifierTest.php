<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Security;

use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Security\WpNonceVerifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

require_once __DIR__ . '/../stubs/wp-request-stubs.php';

/**
 * WP-004, rules 3, 4 and 6.
 *
 * @internal
 */
#[CoversClass(WpNonceVerifier::class)]
final class WpNonceVerifierTest extends TestCase
{
    #[Test]
    public function theActionIsComponentAndTokenIdOnPagesAndWpRestOnRest(): void
    {
        $page = Request::create('https://app.example.test/x', 'POST');
        $rest = Request::create('https://app.example.test/x', 'POST');
        $rest->attributes->set(WpRequestFactory::SURFACE_ATTRIBUTE, WpSurface::Rest->value);

        self::assertSame('acme:middag', $this->verifier()->actionFor($page, 'middag'));
        self::assertSame('acme:delete_order', $this->verifier()->actionFor($page, 'delete_order'));
        self::assertSame('wp_rest', $this->verifier()->actionFor($rest, 'delete_order'));
    }

    #[Test]
    public function aNonceOfAnotherPluginIsRefused(): void
    {
        $request = Request::create('https://app.example.test/x', 'POST');
        $request->headers->set('X-WP-Nonce', (new WpNonceVerifier(new WpComponentContext('other', '1.0.0'), new WpAuthenticator()))->getToken($request, 'middag'));

        self::assertFalse($this->verifier()->isRequestValid($request, 'middag'));
    }

    #[Test]
    public function aForeignOriginIsRefusedEvenWithAValidToken(): void
    {
        // The origin is the stored home or siteurl option (WP-004, rule 13),
        // never the Host header the client sent.
        $saved = [$_GET, $_POST, $_COOKIE, $_SERVER, $GLOBALS['__wp_test_options'] ?? null, $GLOBALS['__wp_test_did_action'] ?? null];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://shop.example.test', 'siteurl' => 'https://shop.example.test'];
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $_GET = [];
        $_COOKIE = [];

        try {
            $token = $this->verifier()->getToken(Request::create('/'), 'middag');

            foreach ([
                'foreign origin' => ['HTTP_ORIGIN' => 'https://evil.example.test', 'HTTP_HOST' => 'shop.example.test'],
                'forged host, origin of that host' => ['HTTP_ORIGIN' => 'https://evil.example.test', 'HTTP_HOST' => 'evil.example.test'],
                'foreign referer' => ['HTTP_REFERER' => 'https://evil.example.test/form', 'HTTP_HOST' => 'shop.example.test'],
                'cross-site fetch' => ['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_HOST' => 'shop.example.test'],
            ] as $case => $headers) {
                foreach ([WpSurface::Admin, WpSurface::Front] as $surface) {
                    $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/x', ...$headers];
                    $_POST = ['_wpnonce' => $token];

                    self::assertFalse($this->verifier()->isRequestValid((new WpRequestFactory())->fromGlobals($surface), 'middag'), $case . ' on ' . $surface->value);
                }
            }

            $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/x', 'HTTP_ORIGIN' => 'https://shop.example.test', 'HTTP_HOST' => 'internal.local'];
            $_POST = ['_wpnonce' => $token];
            self::assertTrue($this->verifier()->isRequestValid((new WpRequestFactory())->fromGlobals(WpSurface::Admin), 'middag'), 'the site origin behind a proxy host');
        } finally {
            [$_GET, $_POST, $_COOKIE, $_SERVER, $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_did_action']] = $saved;
        }
    }

    #[Test]
    public function everyCandidateSourceIsRead(): void
    {
        $token = $this->verifier()->getToken(Request::create('/'), 'middag');

        foreach ([
            static fn (Request $r) => $r->headers->set('X-WP-Nonce', $token),
            static fn (Request $r) => $r->request->set('_wpnonce', $token),
            static fn (Request $r) => $r->query->set('_wpnonce', $token),
            static fn (Request $r) => $r->headers->set('X-CSRF-Token', $token),
        ] as $index => $sign) {
            $request = Request::create('https://app.example.test/x', 'POST');
            $sign($request);
            self::assertTrue($this->verifier()->isRequestValid($request, 'middag'), (string) $index);
        }
    }

    #[Test]
    public function anActionUrlCarriesTheNonceOfTheComponentAndTheTokenId(): void
    {
        $url = $this->verifier()->actionUrl('https://app.example.test/wp-admin/admin.php?page=acme', 'delete_order');

        self::assertSame('https://app.example.test/wp-admin/admin.php?page=acme&_wpnonce=' . rawurlencode(wp_create_nonce('acme:delete_order')), $url);

        // The link of one plugin never carries a nonce another plugin accepts.
        $other = (new WpNonceVerifier(new WpComponentContext('other', '1.0.0'), new WpAuthenticator()))->actionUrl('https://app.example.test/x', 'delete_order');
        self::assertStringNotContainsString(rawurlencode(wp_create_nonce('acme:delete_order')), $other);
    }

    private function verifier(): WpNonceVerifier
    {
        return new WpNonceVerifier(new WpComponentContext('acme', '1.0.0'), new WpAuthenticator());
    }
}
