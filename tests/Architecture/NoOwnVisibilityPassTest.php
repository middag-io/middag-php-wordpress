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
 * WP-011, "Private by default, host entries": the framework's
 * `HostVisibilityPass` is the only code that makes a service public.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoOwnVisibilityPassTest extends TestCase
{
    #[Test]
    public function theLibraryShipsNoVisibilityPass(): void
    {
        $found = [];

        foreach (SourceTokens::all() as $file => $tokens) {
            foreach ($tokens as $token) {
                if ($token->is(T_STRING) && \in_array($token->text, ['setPublic', 'WpHostEntryPublicPass'], true)) {
                    $found[] = $file . ':' . $token->line . ' ' . $token->text;
                }
            }
        }

        self::assertSame([], $found);
    }
}
