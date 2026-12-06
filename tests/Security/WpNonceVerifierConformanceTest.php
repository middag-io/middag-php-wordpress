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

use Middag\Framework\Http\Security\Conformance\CsrfTokenVerifierConformanceTestCase;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Security\WpNonceVerifier;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpFoundation\Request;

/**
 * WP-004: the framework's CSRF verifier kit.
 *
 * @internal
 */
#[CoversClass(WpNonceVerifier::class)]
final class WpNonceVerifierConformanceTest extends CsrfTokenVerifierConformanceTestCase
{
    private ?WpNonceVerifier $verifier = null;

    protected function verifier(): CsrfTokenVerifierInterface
    {
        return $this->verifier ??= new WpNonceVerifier(new WpComponentContext('acme', '1.0.0'), new WpAuthenticator());
    }

    protected function sign(Request $request, string $tokenId): void
    {
        $request->headers->set(WpNonceVerifier::NONCE_HEADER, $this->verifier()->getToken($request, $tokenId));
    }

    protected function signWith(Request $request, string $token): void
    {
        $request->headers->set(WpNonceVerifier::NONCE_HEADER, $token);
    }

    /**
     * Another plugin: its nonce action differs, so its token never validates here.
     */
    protected function anotherSessionVerifier(): CsrfTokenVerifierInterface
    {
        return new WpNonceVerifier(new WpComponentContext('other', '1.0.0'), new WpAuthenticator());
    }
}
