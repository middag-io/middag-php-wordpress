<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Fixture\Rest;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Cors;
use Middag\Framework\Http\Attribute\Csrf;
use Middag\WordPress\Tests\Integration\Http\Fixture\ItemInput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Attribute REST routes of the fixture product: a read and a delete with
 * their own capabilities, a write that maps its payload, public routes, a
 * route without methods, and two routes with a CORS policy.
 *
 * @internal
 */
final class ItemsController
{
    /** @var list<string> each action that ran, in order */
    public static array $ran = [];

    /**
     * @return array{id: string, query: mixed}
     */
    #[Route('/items/{id}', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[Auth(capabilities: ['items.view'])]
    public function show(string $id, Request $request): array
    {
        self::$ran[] = 'show';

        return ['id' => $id, 'query' => $request->query->get('id')];
    }

    /**
     * @return array{deleted: string}
     */
    #[Route('/items/{id}', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    #[Auth(capabilities: ['items.edit'])]
    public function destroy(string $id): array
    {
        self::$ran[] = 'destroy';

        return ['deleted' => $id];
    }

    /**
     * @return array{name: string}
     */
    #[Route('/items', methods: ['POST'])]
    #[Auth(capabilities: ['items.edit'])]
    public function store(#[MapRequestPayload] ItemInput $input): array
    {
        self::$ran[] = 'store';

        return ['name' => $input->name];
    }

    /**
     * @return array{pong: bool}
     */
    #[Route('/ping', methods: ['GET'])]
    #[Auth(login: false)]
    public function ping(): array
    {
        self::$ran[] = 'ping';

        return ['pong' => true];
    }

    /**
     * @return array{received: bool}
     */
    #[Route('/hook', methods: ['POST'])]
    #[Auth(login: false)]
    #[Csrf(disabled: true)]
    public function hook(): array
    {
        self::$ran[] = 'hook';

        return ['received' => true];
    }

    /**
     * @return array{method: string}
     */
    #[Route('/any')]
    #[Auth(capabilities: ['items.view'])]
    public function any(Request $request): array
    {
        self::$ran[] = 'any';

        return ['method' => $request->getMethod()];
    }

    /**
     * @return array{cors: bool}
     */
    #[Route('/cors', methods: ['GET'])]
    #[Auth(login: false)]
    #[Cors(origins: ['https://good.example'], headers: ['X-WP-Nonce'])]
    public function cors(): array
    {
        self::$ran[] = 'cors';

        return ['cors' => true];
    }

    /**
     * @return array{cors: bool}
     */
    #[Route('/cors/items', methods: ['GET'])]
    #[Auth(capabilities: ['items.view'])]
    #[Cors(origins: ['https://good.example'], credentials: true)]
    public function corsItems(): array
    {
        self::$ran[] = 'corsItems';

        return ['cors' => true];
    }
}
