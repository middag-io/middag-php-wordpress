<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture\AccessKit;

use Middag\Framework\Http\Attribute\Auth;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;

/**
 * The REST actions of the access kit product: one that needs the kit's
 * known capability, one the map does not know, and a public one.
 *
 * @internal
 */
#[AsController]
final class KitController
{
    /** @var list<string> */
    public static array $ran = [];

    #[Auth(capabilities: ['known.capability'])]
    public function act(): JsonResponse
    {
        self::$ran[] = 'act';

        return new JsonResponse(['ok' => true]);
    }

    #[Auth(capabilities: ['unmapped.capability'])]
    public function unmapped(): JsonResponse
    {
        self::$ran[] = 'unmapped';

        return new JsonResponse(['ok' => true]);
    }

    #[Auth(login: false)]
    public function open(): JsonResponse
    {
        self::$ran[] = 'open';

        return new JsonResponse(['ok' => true]);
    }
}
