<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Access\App\src;

use Middag\Framework\Exception\MiddagNotFoundException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The addresses of the case that a screen calls. In WordPress a route says a
 * permission, or that it is public: `profile.read` is of whoever signed in, and the
 * one with no declaration is not here, because the plugin does not start with it.
 */
final readonly class Screens
{
    public function __construct(private World $world, private AuthenticatorInterface $authenticator) {}

    #[Route('/health', methods: ['GET'])]
    #[Auth(login: false)]
    public function health(): JsonResponse
    {
        return $this->ran();
    }

    #[Route('/contact', methods: ['POST'])]
    #[Auth(login: false)]
    public function contact(): JsonResponse
    {
        return $this->ran();
    }

    #[Route('/api/profile', methods: ['GET'])]
    #[Auth(capabilities: ['profile.read'])]
    public function profile(): JsonResponse
    {
        return $this->ran();
    }

    #[Route('/api/contracts/{id}', methods: ['GET'])]
    #[Auth(capabilities: ['contract.read'])]
    public function contract(string $id): JsonResponse
    {
        return $this->ran($id);
    }

    #[Route('/api/contracts/{id}', methods: ['POST'])]
    #[Auth(capabilities: ['contract.write'])]
    public function change(string $id, #[MapRequestPayload] NameInput $input): JsonResponse
    {
        return $this->ran($id);
    }

    #[Route('/api/contracts/{id}', methods: ['DELETE'])]
    #[Auth(capabilities: ['contract.write'])]
    public function delete(string $id): JsonResponse
    {
        return $this->ran($id);
    }

    #[Route('/api/bank-account', methods: ['POST'])]
    #[Auth(capabilities: ['contract.write'])]
    public function bankAccount(): JsonResponse
    {
        return $this->ran();
    }

    #[Route('/api/audit', methods: ['GET'])]
    #[Auth(capabilities: ['contract.read', 'audit.read'])]
    public function audit(): JsonResponse
    {
        return $this->ran();
    }

    #[Route('/api/unknown-permission', methods: ['GET'])]
    #[Auth(capabilities: ['nobody.knows'])]
    public function unknownPermission(): JsonResponse
    {
        return $this->ran();
    }

    private function ran(?string $contract = null): JsonResponse
    {
        $world = $this->world->read();

        // The customer of a contract is a rule of the application.
        if ($contract !== null && $world['contracts'][$contract] !== $world['customers'][$this->authenticator->id()]) {
            throw new MiddagNotFoundException('There is no such contract.');
        }

        $this->world->ran();

        return new JsonResponse(['ok' => true]);
    }
}
