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
 * WP-011, "Events and hooks": `HookSupport` is the library's one seam over
 * the WordPress hook functions.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class HookSupportIsTheOnlyHookCallerTest extends TestCase
{
    private const array FUNCTIONS = ['add_action', 'add_filter', 'do_action', 'apply_filters'];

    #[Test]
    public function noOtherClassCallsAddActionAddFilterDoActionApplyFilters(): void
    {
        $calls = [];

        foreach (SourceTokens::all() as $file => $tokens) {
            if ($file === 'Support/HookSupport.php') {
                continue;
            }

            foreach ($tokens as $i => $token) {
                $name = ltrim($token->text, '\\');

                if (!$token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) || !\in_array($name, self::FUNCTIONS, true)) {
                    continue;
                }

                $previous = SourceTokens::previous($tokens, $i);

                if (SourceTokens::next($tokens, $i)?->text === '(' && !$previous?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION])) {
                    $calls[] = $file . ':' . $token->line . ' ' . $name;
                }
            }
        }

        self::assertSame([], $calls);
    }
}
