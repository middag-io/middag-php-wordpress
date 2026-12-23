<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Architecture;

use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Admin\MenuPage;
use Middag\WordPress\Admin\SubMenuPage;
use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Http\Routing\RestRoute;
use Middag\WordPress\Http\Routing\RestRouteAttributeRegistrar;
use Middag\WordPress\Http\Routing\RestRouteRegistrar;
use Middag\WordPress\Http\WpRestKernel;
use PhpToken;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * WP-008, rule 5: only `#[Auth(login: false)]` in the concrete controller
 * body makes a route public. No registrar or route value takes an access
 * parameter, no class of the package builds an opt-out, and no filter or
 * constant opens a route.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoPublicRouteWithoutAttributeTest extends TestCase
{
    /** Parameter names that would carry access into a registration. */
    private const string ACCESS_PARAMETER = '/public|anonymous|access|auth|login|permission|capabilit|nonce|csrf|guard/i';

    #[Test]
    public function onlyTheAttributeMakesARoutePublic(): void
    {
        $found = [];

        foreach ([RestRouteRegistrar::class, RestRouteAttributeRegistrar::class, WpRestKernel::class, PublicRouteRegistrar::class, AdminRouteRegistrar::class, RestRoute::class, MenuPage::class, SubMenuPage::class] as $class) {
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->isConstructor() || $method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }

                foreach ($method->getParameters() as $parameter) {
                    if (preg_match(self::ACCESS_PARAMETER, $parameter->getName()) === 1) {
                        $found[] = sprintf('%s::%s($%s)', $class, $method->getName(), $parameter->getName());
                    }
                }
            }
        }

        // No code builds an opt-out or a public declaration, answers a
        // permission callback with a constant true, or reads access from a
        // filter.
        foreach (SourceTokens::all() as $file => $tokens) {
            $code = implode('', array_map(static fn (PhpToken $token): string => $token->isIgnorable() ? '' : $token->text, $tokens));
            // The same code with every string literal blanked: a message may
            // name the attribute, code may not build it.
            $bare = implode('', array_map(static fn (PhpToken $token): string => $token->isIgnorable() ? '' : ($token->is(\T_CONSTANT_ENCAPSED_STRING) ? "''" : $token->text), $tokens));

            foreach (['AccessRequirements::optOut(' => $bare, 'AccessSource::OptOut,' => $bare, 'newAuth(' => $bare, 'login:false' => $bare, '__return_true' => $code, "'permission_callback'=>'" => $code] as $needle => $haystack) {
                if (str_contains($haystack, $needle)) {
                    $found[] = $file . ': ' . $needle;
                }
            }
        }

        self::assertSame([], $found);
    }
}
