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
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;

/**
 * Front routes of the integration product: an order page that needs a
 * capability and a public page.
 *
 * @internal
 */
#[AsController]
final class PagesController
{
    /** @var list<string> each action the kernel ran, with its arguments */
    public static array $ran = [];

    #[Auth(capabilities: ['orders.view'])]
    public function order(string $id): Response
    {
        self::$ran[] = 'order:' . $id;

        return new Response('order ' . $id);
    }

    #[Auth(login: false)]
    public function welcome(): Response
    {
        self::$ran[] = 'welcome';

        return new Response('welcome');
    }
}
