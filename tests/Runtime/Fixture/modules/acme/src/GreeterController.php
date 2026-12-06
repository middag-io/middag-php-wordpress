<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Fixture\Acme;

use Middag\Framework\Http\Attribute\Auth;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;

/**
 * An action that takes the swappable accessor as an argument. It is public:
 * the swap is what the test proves, not the access gate.
 *
 * @internal
 */
#[AsController]
#[Auth(login: false)]
final class GreeterController
{
    public function __invoke(Greeter $greeter): Response
    {
        return new Response($greeter->greet());
    }
}
