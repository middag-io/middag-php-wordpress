<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture\Front;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Csrf;
use Middag\WordPress\Exception\WordPressAdapterException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;

/**
 * A plugin controller with front routes: an order page that needs a
 * capability and takes its id from the path, a public page, a public form
 * that needs the nonce, a public webhook that opted out of CSRF, and an
 * action that declares nothing (refused as a front route).
 *
 * @internal
 */
#[AsController]
final class OrdersController
{
    /** @var list<string> each action the kernel ran, with its arguments */
    public static array $ran = [];

    #[Auth(capabilities: ['orders.view'])]
    public function show(string $id): Response
    {
        self::$ran[] = 'show:' . $id;

        return new Response('<p>order ' . htmlspecialchars($id) . '</p>');
    }

    #[Auth(login: false)]
    public function hello(): Response
    {
        self::$ran[] = 'hello';

        return new Response('<p>hello</p>', Response::HTTP_OK, ['X-Front' => 'hello']);
    }

    #[Auth(login: false)]
    public function submit(): Response
    {
        self::$ran[] = 'submit';

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    #[Auth(login: false)]
    #[Csrf(disabled: true)]
    public function webhook(): Response
    {
        self::$ran[] = 'webhook';

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    #[Auth(login: false)]
    public function explode(): Response
    {
        self::$ran[] = 'explode';

        throw new RuntimeException('The order store is down.');
    }

    #[Auth(login: false)]
    public function explodeInTheAdapter(): Response
    {
        self::$ran[] = 'explodeInTheAdapter';

        throw new WordPressAdapterException('A WordPress call failed.');
    }

    public function undeclared(): Response
    {
        self::$ran[] = 'undeclared';

        return new Response('<p>undeclared</p>');
    }
}
