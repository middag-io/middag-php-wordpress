<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Integration\App\src;

use Middag\Framework\Exception\MiddagAuthenticationException;
use Middag\Framework\Exception\MiddagNotFoundException;
use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Csrf;
use RuntimeException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

/** The interface of the case, with its errors as an application throws them. */
#[Auth(login: false)]
#[Csrf(disabled: true)]
final class Orders
{
    #[Route('/orders', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        throw new MiddagValidationException('This mark is not one of ours. Start from the first page.', ['mark' => 'invalid_mark']);
    }

    #[Route('/orders/{number}', methods: ['GET'])]
    public function show(int $number, Request $request): JsonResponse
    {
        if ($request->query->has('breaks')) {
            throw new RuntimeException($request->query->getString('breaks'));
        }

        throw new MiddagNotFoundException('It does not exist.');
    }

    #[Route('/orders', methods: ['POST'])]
    public function send(#[MapRequestPayload] Order $order): JsonResponse
    {
        return new JsonResponse(['name' => $order->name]);
    }

    #[Route('/closed', methods: ['GET'])]
    #[Auth(capabilities: ['orders.read'])]
    public function closed(): JsonResponse
    {
        return new JsonResponse([]);
    }

    #[Route('/refused', methods: ['GET'])]
    public function refused(): JsonResponse
    {
        throw new MiddagAuthenticationException();
    }
}
