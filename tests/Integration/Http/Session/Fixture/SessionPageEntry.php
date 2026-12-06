<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Session\Fixture;

use Middag\WordPress\Http\PhpSapiEmitter;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page entry of the session suite's server: `/session/<product>/<path>`
 * runs `<path>` through the product's own HTTP kernel; `<product>` `both`
 * runs it through each product in turn, two plugins in one request, and
 * answers `{"<component>": <body>}`. The response leaves through the
 * adapter's emitter after WordPress queued its own `Cache-Control`
 * (`nocache_headers()`), as on wp-admin.
 */
final class SessionPageEntry
{
    private const array PRODUCTS = [
        'fixture' => [SessionFixtureKernel::class],
        'other' => [OtherSessionKernel::class],
        'both' => [SessionFixtureKernel::class, OtherSessionKernel::class],
    ];

    public static function run(): void
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

        if (preg_match('#^/session/(fixture|other|both)(/.*)$#', $path, $match) !== 1) {
            return;
        }

        nocache_headers();

        $responses = [];

        foreach (self::PRODUCTS[$match[1]] as $kernelClass) {
            $handler = $kernelClass::get(SessionPageHandler::class);

            if ($handler instanceof SessionPageHandler) {
                $responses[$kernelClass::COMPONENT] = $handler->handle($match[2]);
            }
        }

        self::emit($responses);

        exit;
    }

    /**
     * @param array<string, Response> $responses
     */
    private static function emit(array $responses): void
    {
        $emitter = new PhpSapiEmitter();
        $first = reset($responses);

        if (!$first instanceof Response) {
            return;
        }

        $emitter->status($first->getStatusCode());

        foreach ($responses as $response) {
            foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
                foreach ($values as $value) {
                    $emitter->header((string) $name, (string) $value);
                }
            }

            foreach ($response->headers->getCookies() as $cookie) {
                $emitter->header('Set-Cookie', (string) $cookie);
            }
        }

        if (\count($responses) === 1) {
            $emitter->write((string) $first->getContent());

            return;
        }

        $emitter->write((string) json_encode(array_map(
            static fn (Response $response): mixed => json_decode((string) $response->getContent(), true),
            $responses,
        )));
    }
}
