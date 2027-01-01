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

use PhpToken;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-007 rule 5: `WpRequestFactory` is the only code under `src/` that reads
 * a superglobal for a request or calls `Request::createFromGlobals()`; every
 * entry, the gate and the verifier decide on the `Request` it builds, so a
 * client value cannot reach a decision by another path (`$_REQUEST`, a
 * `get_param()` fallback, `php://input`, `filter_input()`).
 *
 * One reader is sanctioned beside it: `WpAuthenticator` computes the
 * stateless verdict once per process from the physical request (the login
 * cookies and the `Authorization` header) and WordPress's state, never from
 * a `Request` (WP-008, rule 7). `ActionSchedulerSupport` reads the `action`
 * of `$_REQUEST` only to tell Action Scheduler's async runner loopback, whose
 * cookies are not the user of the work, so the user context resolves no user
 * there (WP-006 row 9); it feeds no handler. `WpRequestId` asks only whether
 * there is a request method, to tell a web request from a command.
 * `WpSessionCookie` reads the cookie of a visitor at a login (WP-008, rule 24).
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoRequestFromGlobalsOutsideTheFactoryTest extends TestCase
{
    private const array SUPERGLOBALS = ['$_GET', '$_POST', '$_REQUEST', '$_COOKIE', '$_SERVER', '$_FILES', '$_ENV', '$HTTP_RAW_POST_DATA'];

    /** The calls that read request input without the factory. */
    private const array READERS = ['createfromglobals', 'filter_input', 'filter_input_array', 'request_parse_body', 'getallheaders', 'apache_request_headers'];

    /** @var array<string, list<string>> file under src/ => the reads it may make */
    private const array SANCTIONED = [
        'Http/WpRequestFactory.php' => ['$_COOKIE', '$_FILES', '$_GET', '$_POST', '$_SERVER'],
        'Http/Auth/WpAuthenticator.php' => ['$_COOKIE', '$_GET', '$_SERVER'],
        'Http/Session/WpSessionCookie.php' => ['$_COOKIE'],
        'Support/ActionSchedulerSupport.php' => ['$_REQUEST'],
        'Http/WpRequestId.php' => ['$_SERVER'],
    ];

    #[Test]
    public function onlyTheFactoryReadsSuperglobalsForARequest(): void
    {
        $found = [];
        $sanctioned = [];

        foreach (SourceTokens::all() as $file => $tokens) {
            foreach ($this->reads($tokens) as [$read, $line]) {
                if (\in_array($read, self::SANCTIONED[$file] ?? [], true)) {
                    $sanctioned[$file][$read] = true;

                    continue;
                }

                $found[] = sprintf('%s:%d reads %s', $file, $line, $read);
            }
        }

        self::assertSame([], $found, 'Only WpRequestFactory reads the request from the superglobals.');

        // Every sanctioned read still exists: the list never outlives the code.
        foreach (self::SANCTIONED as $file => $reads) {
            $actual = array_keys($sanctioned[$file] ?? []);
            sort($actual);
            self::assertSame($reads, $actual, $file);
        }
    }

    #[Test]
    public function theScanFindsEveryKindOfRead(): void
    {
        $tokens = PhpToken::tokenize(<<<'PHP'
            <?php
            $a = $_REQUEST['x'];
            $b = $GLOBALS['_GET'];
            $c = file_get_contents('php://input');
            $d = Request::createFromGlobals();
            $e = filter_input(INPUT_POST, 'x');
            // $_POST in a comment is not read
            PHP);

        self::assertSame(['$_REQUEST', '$GLOBALS[_GET]', 'php://input', 'createFromGlobals', 'filter_input'], array_column($this->reads($tokens), 0));
    }

    /**
     * @param list<PhpToken> $tokens
     *
     * @return list<array{0: string, 1: int}> each read with its line
     */
    private function reads(array $tokens): array
    {
        $reads = [];

        foreach ($tokens as $index => $token) {
            if ($token->is(T_VARIABLE) && \in_array($token->text, self::SUPERGLOBALS, true)) {
                $reads[] = [$token->text, $token->line];
            } elseif ($token->is(T_VARIABLE) && $token->text === '$GLOBALS') {
                $key = SourceTokens::next($tokens, $index) instanceof PhpToken && SourceTokens::next($tokens, $index)->text === '[' ? SourceTokens::next($tokens, $index + 1) : null;
                $name = $key instanceof PhpToken ? trim($key->text, '\'"') : '';

                if (\in_array('$' . $name, self::SUPERGLOBALS, true)) {
                    $reads[] = ['$GLOBALS[' . $name . ']', $token->line];
                }
            } elseif ($token->is(T_CONSTANT_ENCAPSED_STRING) && str_contains(strtolower($token->text), 'php://input')) {
                $reads[] = ['php://input', $token->line];
            } elseif ($token->is(T_STRING) && \in_array(strtolower($token->text), self::READERS, true)) {
                $reads[] = [$token->text, $token->line];
            }
        }

        return $reads;
    }
}
