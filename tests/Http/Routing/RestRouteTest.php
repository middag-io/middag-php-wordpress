<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Routing;

use InvalidArgumentException;
use Middag\WordPress\Http\Contract\RestControllerInterface;
use Middag\WordPress\Http\Routing\RestRoute;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;

/**
 * WP-008, rule 19: a controller lists its routes as `RestRoute` values that
 * carry a path, one method and an action, and no access.
 *
 * @internal
 */
#[CoversClass(RestRoute::class)]
final class RestRouteTest extends TestCase
{
    #[Test]
    public function signature(): void
    {
        self::assertSame(['routes'], array_map(static fn (ReflectionMethod $method): string => $method->getName(), (new ReflectionClass(RestControllerInterface::class))->getMethods()));
        self::assertSame(['path', 'method', 'action'], array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), (new ReflectionClass(RestRoute::class))->getConstructor()?->getParameters() ?? []));
        self::assertTrue((new ReflectionClass(RestRoute::class))->isReadOnly());
        self::assertTrue((new ReflectionClass(RestRoute::class))->isFinal());
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function aRouteNeedsOneMethodAndAnAction(): void
    {
        foreach ([['/x', 'GET, POST', 'show'], ['/x', '', 'show'], ['/x', 'GET', ''], ['', 'GET', 'show']] as [$path, $method, $action]) {
            try {
                new RestRoute($path, $method, $action);
                self::fail(sprintf('RestRoute("%s", "%s", "%s") was accepted.', $path, $method, $action));
            } catch (InvalidArgumentException) {
            }
        }
    }
}
