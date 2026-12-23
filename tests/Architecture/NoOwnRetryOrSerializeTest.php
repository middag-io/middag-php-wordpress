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

use PhpToken;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-010, rule 5: the messenger of the adapter writes its rows with the
 * framework's serializer only and owns no handler retry. No file of `src/`
 * calls `serialize()` or `unserialize()`, and no class of `src/Bus` defines a
 * retry strategy, a stamp or an attempt counter, or reads Symfony's retry
 * stamp to decide a retry: handler retries are Symfony's listeners.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoOwnRetryOrSerializeTest extends TestCase
{
    #[Test]
    public function busUsesNeitherSerializeNorAHandlerRetry(): void
    {
        $findings = [];

        foreach (SourceTokens::all() as $file => $tokens) {
            foreach ($tokens as $i => $token) {
                $name = ltrim($token->text, '\\');

                if ($token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && \in_array($name, ['serialize', 'unserialize'], true)
                    && SourceTokens::next($tokens, $i)?->text === '('
                    && !SourceTokens::previous($tokens, $i)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION])) {
                    $findings[] = $file . ':' . $token->line . ' calls ' . $name . '()';
                }
            }

            if (!str_starts_with($file, 'Bus/')) {
                continue;
            }

            $source = implode('', array_map(static fn (PhpToken $token): string => $token->text, $tokens));

            foreach ([
                '/implements\s+[^{]*RetryStrategyInterface/' => 'defines a retry strategy',
                '/implements\s+[^{]*StampInterface/' => 'defines a stamp',
                '/RedeliveryStamp::class\s*\)\s*\?->getRetryCount\(\)\s*[<>=]/' => 'decides on the retry count',
                '/\$(attempts?|retries|retryCount)\s*(\+\+|\+=|=\s*\$)/' => 'keeps an attempt counter',
            ] as $pattern => $finding) {
                if (preg_match($pattern, $source) === 1) {
                    $findings[] = $file . ' ' . $finding;
                }
            }
        }

        self::assertSame([], $findings);
    }
}
