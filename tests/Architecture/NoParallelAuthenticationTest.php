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
 * WP-008 rule 1, WP-004 and WP-003: one authentication contract (the
 * framework's `AuthenticatorInterface`, bound to `WpAuthenticator`) and one
 * CSRF verifier. The parallel classes are not part of the package, and no
 * alias stands in for them.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoParallelAuthenticationTest extends TestCase
{
    private const array GONE = [
        'RequestAuthenticatorInterface',
        'WpSessionAuthenticator',
        'WpHttpKernel',
        'CsrfGuard',
        'NonceDeclaration',
        'Nonce',
        'RestRouteMiddlewareInterface',
        'ControllerDeclarations',
        'ControllerMethodOrigin',
    ];

    #[Test]
    public function noRequestAuthenticatorNoWpHttpKernelNoNonceAttributeNoCsrfGuard(): void
    {
        $found = [];

        foreach (SourceTokens::all() as $file => $tokens) {
            foreach ($tokens as $i => $token) {
                $declares = $token->is([\T_CLASS, \T_INTERFACE, \T_TRAIT, \T_ENUM]) && \in_array(SourceTokens::next($tokens, $i)?->text, self::GONE, true);
                $aliases = $token->is(\T_STRING) && strtolower($token->text) === 'class_alias';
                $names = $token->is([\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED]) && \in_array(ltrim(substr((string) strrchr('\\' . $token->text, '\\'), 1), '\\'), array_diff(self::GONE, ['Nonce']), true);

                if ($declares || $aliases || $names) {
                    $found[] = $file . ':' . $token->line . ' ' . $token->text;
                }
            }
        }

        self::assertSame([], $found);
    }
}
