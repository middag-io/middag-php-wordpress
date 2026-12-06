<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture\Admin;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Cors;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A product controller with admin routes: a page render, a state change that
 * redirects, and an action whose own `#[Auth]` adds a second capability to the
 * page's. The CORS policy lets the tests probe the preflight lookup.
 *
 * @internal
 */
#[AsController]
#[Cors(origins: ['https://app.example'], methods: ['GET', 'POST'])]
final class ThingsController
{
    /** Each action the kernel ran, in order. */
    public static array $ran = [];

    #[Route('/things', name: 'things_index', methods: ['GET'])]
    #[Auth(capabilities: ['things.view'])]
    public function index(): Response
    {
        self::$ran[] = 'index';

        return new Response('<p>things</p>', Response::HTTP_OK, ['X-Things' => 'index']);
    }

    #[Route('/things', name: 'things_store', methods: ['POST'])]
    #[Auth(capabilities: ['things.view'])]
    public function store(Request $request): RedirectResponse
    {
        self::$ran[] = 'store';

        return new RedirectResponse('/wp-admin/admin.php?page=admin-fixture-things&saved=' . rawurlencode((string) $request->request->get('name', '')), Response::HTTP_SEE_OTHER);
    }

    #[Route('/things/report', name: 'things_report', methods: ['GET'])]
    #[Auth(capabilities: ['things.report'])]
    public function report(): Response
    {
        self::$ran[] = 'report';

        return new Response('<p>report</p>');
    }

    #[Route('/things/open', name: 'things_open', methods: ['GET'])]
    public function open(): Response
    {
        self::$ran[] = 'open';

        return new Response('<p>open</p>');
    }
}
