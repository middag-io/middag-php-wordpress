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
 * WP-011, "Locators replace the ten `has()` lookups": nothing builds a class
 * named at run time, so a controller or a middleware outside its locator is
 * an error, never a fallback.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoFailOpenFallbackTest extends TestCase
{
    #[Test]
    public function noClassBuildsAControllerOrMiddlewareWithNew(): void
    {
        $found = [];

        foreach (SourceTokens::all() as $file => $tokens) {
            foreach ($tokens as $i => $token) {
                if ($token->is(T_NEW) && SourceTokens::next($tokens, $i)?->is(T_VARIABLE)) {
                    $found[] = $file . ':' . $token->line;
                }

                if ($token->is(T_OBJECT_OPERATOR) && SourceTokens::next($tokens, $i)?->text === 'has') {
                    $found[] = $file . ':' . $token->line . ' ->has()';
                }
            }
        }

        self::assertSame([], $found);
    }
}
