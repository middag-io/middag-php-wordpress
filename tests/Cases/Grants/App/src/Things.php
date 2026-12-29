<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Grants\App\src;

use Middag\Framework\Exception\MiddagConflictException;
use Middag\Framework\Http\Attribute\Auth;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

#[Auth(login: false)]
final class Things
{
    /** @var array<string, string> the state of each thing */
    public static array $states = [];

    #[Route('/things/{id}', methods: ['GET'])]
    public function open(string $id): JsonResponse
    {
        return new JsonResponse(['id' => $id]);
    }

    #[Route('/things/{id}', methods: ['POST'])]
    public function write(string $id): JsonResponse
    {
        if (self::$states[$id] !== 'open') {
            throw new MiddagConflictException('It is published, and is not written any more.');
        }

        return new JsonResponse(['id' => $id]);
    }
}
