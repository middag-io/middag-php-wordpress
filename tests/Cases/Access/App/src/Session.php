<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Access\App\src;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Csrf;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** The end of the sessions. The sign-in is of WordPress, and so is the page where our screen is. */
#[Auth(login: false)]
final readonly class Session
{
    public function __construct(private AuthenticatorInterface $authenticator) {}

    /** It stands for the command of who administers. */
    #[Route('/end-sessions', methods: ['POST'])]
    #[Csrf(disabled: true)]
    public function end(Request $request): Response
    {
        $this->authenticator->endAllSessions($request->query->getInt('sub'));

        return new Response('', Response::HTTP_NO_CONTENT);
    }
}
