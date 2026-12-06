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

use Middag\Framework\Http\Attribute\Auth;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A REST route that says whether its request has a session.
 */
final readonly class StateController
{
    public function __construct(private WpSessionStorage $storage) {}

    #[Route('/state', methods: ['GET'])]
    #[Auth(capabilities: ['session.view'])]
    public function state(Request $request): array
    {
        return ['hasSession' => $request->hasSession(), 'active' => $this->storage->hostSessionActive()];
    }
}
