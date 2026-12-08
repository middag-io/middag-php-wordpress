<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Fixture\Front;

use Middag\Framework\Http\Attribute\Auth;
use Middag\WordPress\Http\Inertia\InertiaAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;

/**
 * An Inertia page of the front fixture plugin, as a wizard step reads it:
 * the page's url must be the URL the browser is on, query included.
 *
 * @internal
 */
#[AsController]
final readonly class WizardController
{
    public function __construct(private InertiaAdapter $inertia) {}

    #[Auth(login: false)]
    public function wizard(Request $request): Response
    {
        // A table names its query under its own key, so it never meets
        // WordPress's own `page`, `paged` or `s`.
        return $this->inertia->render('Wizard/Step', ['tickets' => $request->query->all('tickets')]);
    }
}
