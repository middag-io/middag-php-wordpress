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
 * WP-010, rule 7: the messenger is a system callback. No class of `src/Bus`
 * reads a superglobal, `php://input` or the current user through
 * `get_current_user_id()` or `is_user_logged_in()`; only the user context
 * middleware switches the user, from the message's own stamp, and the
 * recurring tick, to user 0, reading the user once to restore it.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoSuperglobalsInBusTest extends TestCase
{
    private const array READS = ['$_GET', '$_POST', '$_REQUEST', '$_COOKIE', '$_FILES', '$_SERVER', '$_ENV', '$_SESSION', 'php://input', 'get_current_user_id', 'is_user_logged_in', 'current_user_can'];

    #[Test]
    public function busReadsNoSuperglobal(): void
    {
        $findings = [];

        foreach (SourceTokens::all() as $file => $tokens) {
            if (!str_starts_with($file, 'Bus/')) {
                continue;
            }

            foreach ($tokens as $token) {
                if ($token->is([T_COMMENT, T_DOC_COMMENT])) {
                    continue;
                }

                foreach (self::READS as $read) {
                    if (str_contains($token->text, $read)) {
                        $findings[] = $file . ':' . $token->line . ' reads ' . $read;
                    }
                }
            }
        }

        $restore = array_filter($findings, static fn (string $finding): bool => preg_match('/^Bus\/WpRecurringScheduler\.php:\d+ reads get_current_user_id$/', $finding) === 1);

        self::assertCount(1, $restore, 'the recurring tick reads the user once, to restore it');
        self::assertSame([], array_values(array_diff($findings, $restore)));
    }
}
