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
 * WP-009 rule 4: the renderer returns a response and nothing else. It never
 * calls `wp_die()`, `die`, `exit`, `status_header()`, `header()`,
 * `wp_admin_notice()`, `echo` or `print`, and it writes no log line.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoDieInRendererTest extends TestCase
{
    private const string RENDERER = 'Http/WpExceptionRenderer.php';

    /** @var list<string> */
    private const array FORBIDDEN_CALLS = ['wp_die', 'status_header', 'header', 'header_remove', 'setcookie', 'wp_admin_notice', 'nocache_headers', 'error_log', 'trigger_error', 'printf', 'vprintf', 'flush', 'ob_flush'];

    /** @var list<string> */
    private const array LOGGER_METHODS = ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log'];

    #[Test]
    public function rendererCallsNoExit(): void
    {
        $tokens = SourceTokens::all()[self::RENDERER] ?? null;
        self::assertIsArray($tokens, 'the renderer exists');
        $found = [];

        foreach ($tokens as $i => $token) {
            if ($token->is([T_EXIT, T_ECHO, T_PRINT, T_INLINE_HTML])) {
                $found[] = $token->line . ' ' . $token->text;

                continue;
            }

            $next = SourceTokens::next($tokens, $i);
            $previous = SourceTokens::previous($tokens, $i);

            if (!$token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) || $next?->text !== '(') {
                continue;
            }

            $name = strtolower(ltrim($token->text, '\\'));
            $isMethod = $previous?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]) === true;

            if (!$isMethod && \in_array($name, self::FORBIDDEN_CALLS, true)) {
                $found[] = $token->line . ' ' . $name . '()';
            }

            if ($isMethod && \in_array($name, self::LOGGER_METHODS, true)) {
                $found[] = $token->line . ' ->' . $name . '()';
            }
        }

        self::assertSame([], $found, 'the renderer returns a Response; the entry emits it and ErrorListener logs');
    }
}
