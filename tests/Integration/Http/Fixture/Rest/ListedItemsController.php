<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Fixture\Rest;

use Middag\Framework\Http\Attribute\Auth;
use Middag\WordPress\Http\Contract\RestControllerInterface;
use Middag\WordPress\Http\Routing\RestRoute;

/**
 * A REST controller that lists its routes.
 *
 * @internal
 */
#[Auth(capabilities: ['items.view'])]
final class ListedItemsController implements RestControllerInterface
{
    public function routes(): array
    {
        return [new RestRoute('/listed/(?P<id>\d+)', 'GET', 'show')];
    }

    /**
     * @return array{listed: string}
     */
    public function show(string $id): array
    {
        ItemsController::$ran[] = 'listed';

        return ['listed' => $id];
    }
}
