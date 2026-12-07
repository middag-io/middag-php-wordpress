<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture\Front;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;

/**
 * Public pages of a guest plugin: one embeds a form nonce, one does not.
 *
 * @internal
 */
#[AsController]
final readonly class TokenPageController
{
    public function __construct(private CsrfTokenVerifierInterface $verifier) {}

    #[Auth(login: false)]
    public function form(Request $request): Response
    {
        return new Response('<form><input name="_wpnonce" value="' . htmlspecialchars($this->verifier->getToken($request, 'front_fixture')) . '"></form>', Response::HTTP_OK, ['Cache-Control' => 'public, max-age=600']);
    }

    #[Auth(login: false)]
    public function plain(): Response
    {
        return new Response('<p>plain</p>', Response::HTTP_OK, ['Cache-Control' => 'public, max-age=600']);
    }
}
