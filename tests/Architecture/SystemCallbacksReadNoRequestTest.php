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

use Middag\WordPress\Http\Session\WpSessionCookie;
use Middag\WordPress\Http\Session\WpSessionGarbageCollector;
use Middag\WordPress\Http\Session\WpSessionHooks;
use PhpToken;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A system callback reads no request input (WP-011): the session sweep and
 * the login hooks of WP-013 decide from WordPress's own state. At a login the
 * cookie of the visitor says which record ends, and nothing else of the request
 * is read (WP-008, rule 24).
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class SystemCallbacksReadNoRequestTest extends TestCase
{
    private const string REQUEST_INPUT = '/\$_(GET|POST|REQUEST|COOKIE|SERVER|FILES|ENV)\b|\bRequest(Stack)?\b|php:\/\/input|getallheaders|get_param|filter_input/';

    #[Test]
    public function theSessionSweepReadsNoRequestInput(): void
    {
        $source = (string) file_get_contents((string) (new ReflectionClass(WpSessionGarbageCollector::class))->getFileName());

        self::assertSame(0, preg_match_all(self::REQUEST_INPUT, $this->code($source)), 'the sweep reads $wpdb and the clock only');
    }

    #[Test]
    public function theLoginHooksReadOnlyTheTokenFunction(): void
    {
        $code = $this->code((string) file_get_contents((string) (new ReflectionClass(WpSessionHooks::class))->getFileName()));

        self::assertSame(0, preg_match_all(self::REQUEST_INPUT, $code));
        self::assertSame(1, substr_count($code, 'wp_get_session_token('), 'wp_logout reads the logged-in cookie through wp_get_session_token(), once');
    }

    /**
     * The value is read by the name of this cookie, goes to the check of the
     * signature, and to no other code.
     */
    #[Test]
    public function aLoginReadsOnlyTheCookieOfTheVisitor(): void
    {
        $code = $this->code((string) file_get_contents((string) (new ReflectionClass(WpSessionCookie::class))->getFileName()));

        self::assertSame(1, preg_match_all(self::REQUEST_INPUT, $code));
        self::assertMatchesRegularExpression('/function idOfTheBrowser\(\): \?string\s*\{\s*\$value = \$_COOKIE\[\$this->name\(\)\] \?\? null;\s*return \\\is_string\(\$value\) \? \$this->verify\(\$value\) : null;\s*\}/', $code);
    }

    /**
     * The source without comments.
     */
    private function code(string $source): string
    {
        $code = '';

        foreach (PhpToken::tokenize($source) as $token) {
            if (!$token->is([T_COMMENT, T_DOC_COMMENT])) {
                $code .= $token->text;
            }
        }

        return $code;
    }
}
