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
 * WP-004, rule 3: `SecuritySupport` is the one seam over `wp_create_nonce()`
 * and `wp_verify_nonce()`; no other class under `src/` calls a nonce
 * function, and `check_admin_referer()` and `check_ajax_referer()`, which end
 * the request with `wp_die()`, are never called. The one other nonce function
 * the ADR names is `wp_nonce_url()`, in `WpNonceVerifier::actionUrl()` (rule 1,
 * the GET action link of WP-008 rule 25).
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoNonceFunctionOutsideTheSeamTest extends TestCase
{
    /** The WordPress functions that create, verify or end a request on a nonce. */
    private const array NONCE_FUNCTIONS = [
        'wp_create_nonce',
        'wp_verify_nonce',
        'check_admin_referer',
        'check_ajax_referer',
        'wp_nonce_field',
        'wp_nonce_url',
        'wp_nonce_tick',
        'wp_nonce_ays',
        'wp_referer_field',
    ];

    /** The one call of each function the ADR allows, by file. */
    private const array ALLOWED = [
        'Support/SecuritySupport.php' => ['wp_create_nonce', 'wp_verify_nonce'],
        'Security/WpNonceVerifier.php' => ['wp_nonce_url'],
    ];

    #[Test]
    public function onlySecuritySupportCallsNonceFunctions(): void
    {
        $calls = [];
        $allowed = [];

        foreach (SourceTokens::all() as $file => $tokens) {
            foreach ($tokens as $i => $token) {
                $name = strtolower(ltrim($token->text, '\\'));

                if (!$token->is([\T_STRING, \T_NAME_FULLY_QUALIFIED, \T_CONSTANT_ENCAPSED_STRING]) || !\in_array(trim($name, '\'"'), self::NONCE_FUNCTIONS, true)) {
                    continue;
                }

                $function = trim($name, '\'"');

                // A string that names the function (call_user_func('wp_verify_nonce'), a callable) counts as a call.
                // The seam names its own functions in function_exists().
                if ($token->is(\T_CONSTANT_ENCAPSED_STRING)) {
                    if (\in_array($function, self::ALLOWED[$file] ?? [], true)) {
                        continue;
                    }

                    $calls[] = $file . ':' . $token->line . ' ' . $function . ' (named in a string)';

                    continue;
                }

                $previous = SourceTokens::previous($tokens, $i);

                if (SourceTokens::next($tokens, $i)?->text !== '(' || $previous?->is([\T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR, \T_DOUBLE_COLON, \T_FUNCTION])) {
                    continue;
                }

                if (\in_array($function, self::ALLOWED[$file] ?? [], true)) {
                    $allowed[] = $file . ' ' . $function;

                    continue;
                }

                $calls[] = $file . ':' . $token->line . ' ' . $function;
            }
        }

        self::assertSame([], $calls, 'a nonce function is called outside SecuritySupport (WP-004, rule 3)');

        // The scan sees the seam's own calls, so it is not blind.
        sort($allowed);
        self::assertSame(['Security/WpNonceVerifier.php wp_nonce_url', 'Support/SecuritySupport.php wp_create_nonce', 'Support/SecuritySupport.php wp_verify_nonce'], array_values(array_unique($allowed)));
    }
}
