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

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;

/**
 * An action that takes the swappable accessor as an argument.
 *
 * @internal
 */
#[AsController]
final class GreeterController
{
    public function __invoke(Greeter $greeter): Response
    {
        return new Response($greeter->greet());
    }
}
