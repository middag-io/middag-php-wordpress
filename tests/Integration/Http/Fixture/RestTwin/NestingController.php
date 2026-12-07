<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Fixture\RestTwin;

use Middag\Framework\Http\Attribute\Auth;
use Middag\WordPress\Http\Contract\RestControllerInterface;
use Middag\WordPress\Http\Routing\RestRoute;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Integration\Http\Fixture\RestFixtureKernel;
use WP_Hook;
use WP_REST_Request;

/**
 * The second REST plugin's route: it dispatches the first plugin's public
 * route with rest_do_request(), as a plugin that reuses another's endpoint,
 * and reports what the nested handling left.
 *
 * @internal
 */
#[Auth(login: false)]
final class NestingController implements RestControllerInterface
{
    public function routes(): array
    {
        return [new RestRoute('/nest', 'GET', 'nest')];
    }

    /**
     * @return array{inner_status: int, serving: ?string, armed_by_inner: int}
     */
    public function nest(): array
    {
        $before = self::shutdownCallbacks();
        $inner = rest_do_request(new WP_REST_Request('GET', '/' . RestFixtureKernel::COMPONENT . '/v1/ping'));

        return ['inner_status' => $inner->get_status(), 'serving' => WpKernel::servingComponent(), 'armed_by_inner' => self::shutdownCallbacks() - $before];
    }

    private static function shutdownCallbacks(): int
    {
        $hook = $GLOBALS['wp_filter']['shutdown'] ?? null;

        return $hook instanceof WP_Hook ? array_sum(array_map('count', $hook->callbacks)) : 0;
    }
}
