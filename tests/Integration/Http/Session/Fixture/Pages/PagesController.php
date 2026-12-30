<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Session\Fixture\Pages;

use Closure;
use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\WordPress\Http\Controller\AbstractWpController;
use Middag\WordPress\Http\Inertia\InertiaAdapter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The pages of a session suite plugin: each answers what the framework
 * shared for the page (`flash`, `errors`, `csrfToken`) as JSON.
 */
final class PagesController extends AbstractWpController
{
    #[Route('/page', methods: ['GET'])]
    #[Auth(login: false)]
    public function page(): JsonResponse
    {
        $shared = InertiaManager::getShared();
        $flash = $shared['flash'] ?? null;

        // An Inertia page: the response that shows the shared props.
        return new JsonResponse([
            // A closure when the framework reads the messages only for the page that shows them.
            'flash' => $flash instanceof Closure ? $flash() : $flash,
            'errors' => $shared['errors'] ?? null,
            'csrfToken' => $shared['csrfToken'] ?? null,
        ], headers: ['X-Inertia' => 'true']);
    }

    /**
     * A JSON answer that shows no page.
     */
    #[Route('/json', methods: ['GET'])]
    #[Auth(login: false)]
    public function json(): JsonResponse
    {
        return new JsonResponse(['page' => false]);
    }

    /**
     * Sends the browser to another site, with a message for when it comes back.
     */
    #[Route('/away/{how}', methods: ['GET'])]
    #[Auth(login: false)]
    public function away(string $how, InertiaAdapter $inertia): Response
    {
        $this->flash('success', 'added on the way');

        return $how === 'location' ? $inertia->location('https://pay.example/checkout') : new RedirectResponse('https://pay.example/checkout');
    }

    #[Route('/flash', methods: ['POST'])]
    #[Auth(login: false)]
    public function flashMessage(Request $request): RedirectResponse
    {
        $this->flash('success', (string) $request->request->get('text', ''));

        return new RedirectResponse('/session/page', Response::HTTP_SEE_OTHER);
    }

    #[Route('/form', methods: ['POST'])]
    #[Auth(login: false)]
    public function form(): never
    {
        throw new MiddagValidationException('The form has errors.', ['name' => ['The name is required.']]);
    }

    /**
     * A response that asked to be cached publicly and read the session;
     * `?write=1` writes it too, which gives an anonymous visitor a cookie.
     */
    #[Route('/cacheable', methods: ['GET'])]
    #[Auth(login: false)]
    public function cacheable(Request $request): Response
    {
        $request->getSession()->get('note');

        if ($request->query->has('write')) {
            $request->getSession()->set('note', 'visitor');
        }

        $response = new Response('cacheable');
        $response->setPublic();
        $response->setMaxAge(3600);

        if ($request->query->has('optout')) {
            $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        }

        return $response;
    }
}
