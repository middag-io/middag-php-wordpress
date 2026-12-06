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
