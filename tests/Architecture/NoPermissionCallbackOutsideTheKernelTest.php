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

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-008, rule 19: `WpRestKernel::registerRoute()` is the only code under
 * `src/` that calls `register_rest_route()` or writes a
 * `permission_callback`.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoPermissionCallbackOutsideTheKernelTest extends TestCase
{
    #[Test]
    public function onlyRegisterRouteWritesRegisterRestRoute(): void
    {
        $found = [];

        foreach (SourceTokens::all() as $file => $tokens) {
            $function = null;

            foreach ($tokens as $i => $token) {
                if ($token->is(\T_FUNCTION)) {
                    $function = SourceTokens::next($tokens, $i)?->text;
                }

                $named = ($token->is([\T_STRING, \T_NAME_FULLY_QUALIFIED]) && ltrim($token->text, '\\') === 'register_rest_route')
                    || ($token->is(\T_CONSTANT_ENCAPSED_STRING) && trim($token->text, '\'"') === 'permission_callback');

                if ($named) {
                    $found[] = $file . '::' . $function;
                }
            }
        }

        self::assertSame(['Http/WpRestKernel.php::registerRoute', 'Http/WpRestKernel.php::registerRoute'], $found);
    }
}
