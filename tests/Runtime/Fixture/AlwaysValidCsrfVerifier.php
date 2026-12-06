<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture;

use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * A CSRF verifier that accepts every request: what a product must not bind.
 *
 * @internal
 */
final readonly class AlwaysValidCsrfVerifier implements CsrfTokenVerifierInterface
{
    public function getToken(Request $request, string $tokenId): string
    {
        return 'any';
    }

    public function isRequestValid(Request $request, string $tokenId): bool
    {
        return true;
    }
}
