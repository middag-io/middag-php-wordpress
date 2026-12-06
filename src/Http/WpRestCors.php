<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http;

use Middag\Framework\Http\Attribute\Cors;
use ReflectionClass;
use ReflectionMethod;

/**
 * The CORS headers of a REST route of {@see WpRestKernel} (WP-008, rule 17).
 *
 * WordPress core sends its own CORS headers on every REST response
 * (`rest_send_cors_headers()`): it echoes any `Origin` with credentials. On
 * a route of the kernel the only CORS policy is the action's `#[Cors]`, read
 * and applied as the framework's `CorsListener` does: the method's attribute,
 * else the attribute on the controller class itself; a listed origin is
 * echoed, `*` answers any origin without credentials, and any other origin,
 * or a route without `#[Cors]`, gets no `Access-Control-*` header.
 *
 * @internal
 */
final class WpRestCors
{
    /** Every `Access-Control-*` response header, the ones WordPress core sends included. */
    public const array HEADERS = [
        'Access-Control-Allow-Origin',
        'Access-Control-Allow-Methods',
        'Access-Control-Allow-Headers',
        'Access-Control-Allow-Credentials',
        'Access-Control-Expose-Headers',
        'Access-Control-Max-Age',
    ];

    /**
     * The `#[Cors]` of an action: the method's, else the controller class's.
     */
    public static function policy(string $controllerClass, string $action): ?Cors
    {
        if (!class_exists($controllerClass)) {
            return null;
        }

        $attributes = method_exists($controllerClass, $action) ? (new ReflectionMethod($controllerClass, $action))->getAttributes(Cors::class) : [];

        if ($attributes === []) {
            $attributes = (new ReflectionClass($controllerClass))->getAttributes(Cors::class);
        }

        return $attributes === [] ? null : $attributes[0]->newInstance();
    }

    /**
     * The headers of an actual response (success or refusal).
     *
     * @return array<string, string>
     */
    public static function actual(?Cors $cors, ?string $origin): array
    {
        $allowOrigin = self::allowOrigin($cors, $origin);

        if (!$cors instanceof Cors || $allowOrigin === null) {
            return [];
        }

        $headers = ['Access-Control-Allow-Origin' => $allowOrigin];

        if ($cors->credentials) {
            $headers['Access-Control-Allow-Credentials'] = 'true';
        }

        if ($cors->exposeHeaders !== []) {
            $headers['Access-Control-Expose-Headers'] = implode(', ', $cors->exposeHeaders);
        }

        return $headers;
    }

    /**
     * The headers of a preflight for the requested method. A method outside
     * the policy's list, like an origin outside its origins, gets none.
     *
     * @return array<string, string>
     */
    public static function preflight(?Cors $cors, string $origin, string $requestedMethod): array
    {
        if (!$cors instanceof Cors) {
            return [];
        }

        $methods = array_map(strtoupper(...), $cors->methods);
        $allowOrigin = self::allowOrigin($cors, $origin);

        if ($allowOrigin === null || ($methods !== [] && !\in_array($requestedMethod, $methods, true))) {
            return [];
        }

        $headers = [
            'Access-Control-Allow-Origin' => $allowOrigin,
            'Access-Control-Allow-Methods' => implode(', ', $methods !== [] ? $methods : [$requestedMethod]),
        ];

        if ($cors->headers !== []) {
            $headers['Access-Control-Allow-Headers'] = implode(', ', $cors->headers);
        }

        if ($cors->credentials) {
            $headers['Access-Control-Allow-Credentials'] = 'true';
        }

        if ($cors->maxAge !== null) {
            $headers['Access-Control-Max-Age'] = (string) $cors->maxAge;
        }

        return $headers;
    }

    private static function allowOrigin(?Cors $cors, ?string $origin): ?string
    {
        if (!$cors instanceof Cors || $origin === null || $origin === '') {
            return null;
        }

        if (\in_array('*', $cors->origins, true)) {
            return '*';
        }

        return \in_array($origin, $cors->origins, true) ? $origin : null;
    }
}
