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
use Middag\Framework\Http\Attribute\Csrf;
use Middag\WordPress\Tests\Runtime\Fixture\ThingInput;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A product controller with admin routes: a page render, a state change that
 * redirects, actions whose own `#[Auth]` adds a second capability to the
 * page's, state changes with their own `#[Csrf]`, a streamed and a file body,
 * and routes that probe which page a route belongs to: an open route of the
 * `reports` page, `things` patterns whose parameters reach into the
 * `reports` base (two of them behind a condition on an `X-Probe` header, one
 * listed before an open `reports` route of the same path, one on `http`
 * only, which the matcher redirects to from the `https` admin), a route whose
 * condition cannot be evaluated, and `/thingsx` next to the `/things` base. The CORS policy lets the tests probe the preflight lookup.
 *
 * @internal
 */
#[AsController]
#[Cors(origins: ['https://app.example'], methods: ['GET', 'POST'])]
final class ThingsController
{
    /** @var list<string> each action the kernel ran, in order */
    public static array $ran = [];

    /** The file the file action sends; set by the test that calls it. */
    public static string $file = '';

    /** The Content-Type of the file action's response; null sends none. */
    public static ?string $fileType = null;

    #[Route('/things', name: 'things_index', methods: ['GET'])]
    #[Auth(capabilities: ['things.view'])]
    public function index(): Response
    {
        self::$ran[] = 'index';

        $response = new Response('<p>things</p>', Response::HTTP_OK, ['X-Things' => 'index']);
        $response->headers->setCookie(Cookie::create('things_seen', '1'));

        return $response;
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

    #[Route('/things/legacy', name: 'things_legacy', methods: ['GET'])]
    #[Auth(capabilities: ['things.view'])]
    public function legacy(): RedirectResponse
    {
        self::$ran[] = 'legacy';

        return new RedirectResponse('/wp-admin/admin.php?page=admin-fixture-things', Response::HTTP_FOUND);
    }

    #[Route('/things/data', name: 'things_data', methods: ['GET'])]
    #[Auth(capabilities: ['things.view'])]
    public function data(): JsonResponse
    {
        self::$ran[] = 'data';

        return new JsonResponse(['things' => []]);
    }

    #[Route('/things/open', name: 'things_open', methods: ['GET'])]
    public function open(): Response
    {
        self::$ran[] = 'open';

        return new Response('<p>open</p>');
    }

    #[Route('/things/audit', name: 'things_audit', methods: ['GET'])]
    #[Auth(capabilities: ['things.report'])]
    public function audit(): Response
    {
        self::$ran[] = 'audit';

        return new Response('<p>audit</p>');
    }

    #[Route('/things/{group}/{id}/detail', name: 'things_detail', methods: ['GET'])]
    public function detail(): Response
    {
        self::$ran[] = 'detail';

        return new Response('<p>detail</p>');
    }

    #[Route('/things/{a}/cond', name: 'things_cond', methods: ['GET'], condition: "request.headers.get('X-Probe') == '1'")]
    public function cond(): Response
    {
        self::$ran[] = 'cond';

        return new Response('<p>cond</p>');
    }

    #[Route('/things/{a}/{b}/probe', name: 'things_probe', methods: ['GET'], condition: "request.headers.get('X-Probe') == '1'")]
    public function probe(): Response
    {
        self::$ran[] = 'probe';

        return new Response('<p>probe</p>');
    }

    #[Route('/things/report/{b}/probe', name: 'things_report_probe', methods: ['GET'])]
    public function reportProbe(): Response
    {
        self::$ran[] = 'report_probe';

        return new Response('<p>report probe</p>');
    }

    #[Route('/things/{a}/plain', name: 'things_plain', methods: ['GET'], schemes: ['http'])]
    #[Auth(capabilities: ['things.view'])]
    public function plain(): Response
    {
        self::$ran[] = 'plain';

        return new Response('<p>plain</p>');
    }

    #[Route('/things/broken', name: 'things_broken', methods: ['GET'], condition: 'undefined_function()')]
    #[Auth(capabilities: ['things.view'])]
    public function broken(): Response
    {
        self::$ran[] = 'broken';

        return new Response('<p>broken</p>');
    }

    #[Route('/things/report/open', name: 'things_report_open', methods: ['GET', 'POST'])]
    public function reportOpen(): Response
    {
        self::$ran[] = 'report_open';

        return new Response('<p>report open</p>');
    }

    #[Route('/thingsx', name: 'things_x', methods: ['GET'])]
    #[Auth(capabilities: ['things.view'])]
    public function thingsX(): Response
    {
        self::$ran[] = 'things_x';

        return new Response('<p>thingsx</p>');
    }

    #[Route('/things/hook', name: 'things_hook', methods: ['POST'])]
    #[Auth(capabilities: ['things.view'])]
    #[Csrf(disabled: true)]
    public function hook(): Response
    {
        self::$ran[] = 'hook';

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    #[Route('/things/create', name: 'things_create', methods: ['POST'])]
    #[Auth(capabilities: ['things.view'])]
    public function create(#[MapRequestPayload] ThingInput $input): JsonResponse
    {
        self::$ran[] = 'create';

        return new JsonResponse(['name' => $input->name], Response::HTTP_CREATED);
    }

    #[Route('/things/remove', name: 'things_remove', methods: ['POST'])]
    #[Auth(capabilities: ['things.view'])]
    #[Csrf(id: 'remove_thing')]
    public function remove(): Response
    {
        self::$ran[] = 'remove';

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    #[Route('/things/stream', name: 'things_stream', methods: ['GET'])]
    #[Auth(capabilities: ['things.view'])]
    public function stream(): StreamedResponse
    {
        self::$ran[] = 'stream';

        return new StreamedResponse(static function (): void {
            echo '<p>streamed</p>';
        });
    }

    #[Route('/things/file', name: 'things_file', methods: ['GET'])]
    #[Auth(capabilities: ['things.view'])]
    public function file(): BinaryFileResponse
    {
        self::$ran[] = 'file';

        $response = new BinaryFileResponse(self::$file);
        $response->headers->remove('Content-Type');

        if (self::$fileType !== null) {
            $response->headers->set('Content-Type', self::$fileType);
        }

        return $response;
    }
}
