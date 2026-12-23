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
 * WP-003 and WP-006 rule 6: two plugins share one PHP process, so no class
 * of `src/` reads or writes the framework's process-wide `HostContext` slot;
 * an end gets the plugin's identity from its own component context.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoHostContextSlotTest extends TestCase
{
    #[Test]
    public function noLibraryClassReadsTheHostContextSlot(): void
    {
        $found = [];

        foreach (SourceTokens::all() as $file => $tokens) {
            foreach ($tokens as $token) {
                if ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) && preg_match('/(^|\\\)HostContext$/', $token->text) === 1) {
                    $found[] = $file . ':' . $token->line . ' ' . $token->text;
                }
            }
        }

        self::assertSame([], $found);
    }
}
