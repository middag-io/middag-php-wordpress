<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http;

use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Tests\Integration\Http\Fixture\Rest\ItemsController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use WP_REST_Response;

/**
 * WP-008, rule 17: the CORS preflight of a route of the kernel is answered
 * on the real REST server before WordPress's `OPTIONS` handler and before
 * authentication, with the headers of the route's `#[Cors]` only.
 *
 * @internal
 */
#[CoversClass(WpRestKernel::class)]
final class RestCorsPreflightTest extends RestFixtureTestCase
{
    #[Test]
    public function aPreflightOfARouteWithoutCorsGetsNoCorsHeaderAndNoRouteData(): void
    {
        foreach (['nobody', 'editor'] as $user) {
            $this->as($user);

            $response = $this->preflight('/items/5', 'https://evil.example', 'DELETE');

            self::assertSame(204, $response->get_status(), $user);
            self::assertNull($response->get_data(), $user);
            self::assertSame([], $this->corsHeaders($response), $user);
        }

        self::assertSame([], ItemsController::$ran);
    }

    #[Test]
    public function aPreflightIsAnsweredBeforeAuthenticationWithThePolicyOfTheRoute(): void
    {
        $response = $this->preflight('/cors/items', 'https://good.example', 'GET');

        self::assertSame(204, $response->get_status());
        self::assertSame([
            'Access-Control-Allow-Origin' => 'https://good.example',
            'Access-Control-Allow-Methods' => 'GET',
            'Access-Control-Allow-Credentials' => 'true',
        ], $this->corsHeaders($response));

        $public = $this->preflight('/cors', 'https://good.example', 'GET');
        self::assertSame([
            'Access-Control-Allow-Origin' => 'https://good.example',
            'Access-Control-Allow-Methods' => 'GET',
            'Access-Control-Allow-Headers' => 'X-WP-Nonce',
        ], $this->corsHeaders($public));

        self::assertSame([], ItemsController::$ran);
    }

    #[Test]
    public function aPreflightFromAnOriginOrForAMethodOutsideThePolicyGetsNoCorsHeader(): void
    {
        self::assertSame([], $this->corsHeaders($this->preflight('/cors', 'https://evil.example', 'GET')));
        self::assertSame([], $this->corsHeaders($this->preflight('/cors', 'https://good.example', 'DELETE')));
        self::assertSame(204, $this->preflight('/cors', 'https://good.example', 'DELETE')->get_status());
        self::assertSame([], ItemsController::$ran);
    }

    private function preflight(string $path, string $origin, string $method): WP_REST_Response
    {
        return $this->dispatch('OPTIONS', $path, ['Origin' => $origin, 'Access-Control-Request-Method' => $method]);
    }

    /**
     * @return array<string, string>
     */
    private function corsHeaders(WP_REST_Response $response): array
    {
        return array_filter($response->get_headers(), static fn (mixed $value, mixed $name): bool => \is_string($name) && str_starts_with(strtolower($name), 'access-control-'), ARRAY_FILTER_USE_BOTH);
    }
}
