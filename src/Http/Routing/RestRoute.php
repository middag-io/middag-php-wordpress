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

use InvalidArgumentException;
use Middag\WordPress\Http\Contract\RestControllerInterface;

/**
 * One REST route of a {@see RestControllerInterface} controller: the
 * WordPress route path (a `register_rest_route()` pattern, captures as
 * `(?P<name>...)`), one HTTP method and the action method of the controller.
 *
 * It carries no access: the action's `#[Auth]` and `#[Csrf]` decide, read by
 * the framework's requirement reader (WP-008, rules 5 and 19).
 *
 * @api
 */
final readonly class RestRoute
{
    /**
     * @throws InvalidArgumentException when the path, the method or the action is empty
     */
    public function __construct(
        public string $path,
        public string $method,
        public string $action,
    ) {
        if (trim($path, '/') === '' && $path !== '/') {
            throw new InvalidArgumentException('A REST route needs a path.');
        }

        if (1 !== preg_match('/^[A-Za-z]+$/', $method)) {
            throw new InvalidArgumentException(sprintf('The REST route "%s" needs one HTTP method, not "%s".', $path, $method));
        }

        if (1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $action)) {
            throw new InvalidArgumentException(sprintf('The REST route "%s" needs the name of an action method, not "%s".', $path, $action));
        }
    }
}
