<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\VersionSkew\App\src;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Csrf;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Http\Inertia\InertiaAdapter;
use Middag\Framework\Http\Inertia\InertiaResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;

/** A page, and the save of its form. */
#[Csrf(disabled: true)]
#[Auth(login: false)]
final class PageController extends AbstractController
{
    public static bool $saved = false;

    #[Route('/page', methods: ['GET'])]
    public function page(): InertiaResponse
    {
        return InertiaAdapter::render('Page');
    }

    #[Route('/page', methods: ['POST'])]
    public function save(): RedirectResponse
    {
        self::$saved = true;

        return $this->redirect('/page', 303);
    }
}
