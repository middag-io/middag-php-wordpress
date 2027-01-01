<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Architecture;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-010, rule 11: a refused user reaches the failure transport through the
 * Worker and the official listener. No file of `src/` builds a
 * `WorkerMessageFailedEvent` by hand.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoManualFailureEventTest extends TestCase
{
    #[Test]
    public function noCodeBuildsAWorkerMessageFailedEvent(): void
    {
        $findings = [];

        foreach (SourceTokens::all() as $file => $tokens) {
            foreach ($tokens as $index => $token) {
                if ($token->is(T_NEW) && str_contains(SourceTokens::next($tokens, $index)->text ?? '', 'WorkerMessageFailedEvent')) {
                    $findings[] = $file . ':' . $token->line;
                }
            }
        }

        self::assertSame([], $findings);
    }
}
