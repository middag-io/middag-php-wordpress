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

use Middag\WordPress\Http\WpResponseEmitter;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page entry of the session suite's server: `/session/<plugin>/<path>`
 * runs `<path>` through the plugin's own HTTP kernel; `<plugin>` `both`
 * runs it through each plugin in turn, two plugins in one request, and
 * answers `{"<component>": <body>}`. The response leaves through the
 * adapter's emitter after WordPress queued its own `Cache-Control`
 * (`nocache_headers()`), as on wp-admin.
 */
final class SessionPageEntry
{
    private const array PLUGINS = [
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

        foreach (self::PLUGINS[$match[1]] as $kernelClass) {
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
        $first = reset($responses);

        if (!$first instanceof Response) {
            return;
        }

        // One response with the first plugin's status, every plugin's
        // headers and cookies, and the bodies (one, or a JSON list).
        $body = \count($responses) === 1
            ? (string) $first->getContent()
            : (string) json_encode(array_map(
                static fn (Response $response): mixed => json_decode((string) $response->getContent(), true),
                $responses,
            ));
        $combined = new Response($body, $first->getStatusCode());
        $seen = [];

        foreach ($responses as $response) {
            foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
                if (strtolower((string) $name) === 'date') {
                    continue;
                }

                // The first plugin's value replaces the bag's default, a later
                // plugin's appends.
                $key = strtolower((string) $name);
                $combined->headers->set((string) $name, array_values($values), !isset($seen[$key]));
                $seen[$key] = true;
            }

            foreach ($response->headers->getCookies() as $cookie) {
                $combined->headers->setCookie($cookie);
            }
        }

        (new WpResponseEmitter(new NullLogger()))->emit($combined);
    }
}
