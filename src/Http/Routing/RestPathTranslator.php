<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Routing;

use Symfony\Component\Routing\Route;

/**
 * Translates a Symfony route path into a WordPress REST route path.
 *
 * `#[Route]` attributes carry Symfony placeholders (`/notes/{id}`) plus
 * a separate requirements map (`['id' => '\d+']`) and defaults; WordPress
 * `register_rest_route` wants the constraint inline as a named capture group
 * (`/notes/(?P<id>\d+)`). The pattern is the one Symfony's own compiler builds
 * for the route, so the translation matches the same paths the Symfony matcher
 * does:
 *
 * - a placeholder without a requirement matches one path segment (`[^/]+`), and
 *   stops at the next separator character of the path (`/{name}.{ext}`);
 * - trailing placeholders that have a default are optional, together with the
 *   separator before them (`/notes(?:/(?P<page>\d+))?`);
 * - literal text is escaped (`/feed.xml` becomes `/feed\.xml`).
 *
 * @internal
 */
final class RestPathTranslator
{
    /**
     * @param array<string, string> $requirements placeholder name => regex
     * @param array<string, mixed>  $defaults     placeholder name => default value; a placeholder with a default is optional when it ends the path
     */
    public static function toWordPress(string $path, array $requirements = [], array $defaults = []): string
    {
        $regex = (new Route($path, $defaults, $requirements))->compile()->getRegex();

        // Drop the delimiters and flags of the compiled pattern: `{^...$}sD`.
        $pattern = substr($regex, 2, -4);

        // Symfony's default placeholder pattern is possessive (`[^/]++`); the
        // plain quantifier is the same set of paths and reads better.
        return (string) preg_replace('/(\(\?P<\w+>\[\^[^\]]+\])\+\+\)/', '$1+)', $pattern);
    }
}
