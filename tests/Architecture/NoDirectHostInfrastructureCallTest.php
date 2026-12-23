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
 * WP-012 rule 3: the WordPress mail, HTTP and cache functions are called only
 * by the class that is the port's end, and the transient functions also by
 * the two classes whose records own a transient of their own (the session
 * records of WP-013 and the version notice of WP-011).
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoDirectHostInfrastructureCallTest extends TestCase
{
    /** @var array<string, list<string>> a function pattern and the files of src/ that may call it */
    private const array OWNERS = [
        '/^wp_mail$/' => ['Mail/WpMailTransport.php'],
        '/^(wp_remote_\w+|wp_safe_remote_\w+|wp_http_validate_url|_wp_http_get_object|wp_http_supports)$/' => ['Http/Client/WpDestinationGuard.php'],
        '/^wp_cache_\w+$/' => ['Cache/WpObjectCacheAdapter.php', 'Support/CacheSupport.php'],
        '/^(get|set|delete)_transient$/' => ['Cache/WpObjectCacheAdapter.php', 'Support/TransientSupport.php', 'Http/Session/WpSessionStorage.php', 'Http/Session/WpSessionGarbageCollector.php'],
        '/^(get|set|delete)_site_transient$/' => ['Support/TransientSupport.php', 'Runtime/WpLibraryVersionNotice.php'],
    ];

    #[Test]
    public function callsStayInsideTheAdapters(): void
    {
        $offenders = [];
        $seen = [];

        foreach (SourceTokens::all() as $file => $tokens) {
            foreach ($tokens as $index => $token) {
                if (!$token->is([T_STRING, T_NAME_FULLY_QUALIFIED])) {
                    continue;
                }

                $next = SourceTokens::next($tokens, $index);
                $previous = $this->previous($tokens, $index);

                if ($next?->text !== '(' || \in_array($previous?->text, ['->', '?->', '::', 'function', 'new'], true)) {
                    continue;
                }

                $name = ltrim($token->text, '\\');

                foreach (self::OWNERS as $pattern => $owners) {
                    if (preg_match($pattern, $name) === 1) {
                        $seen[$pattern] = true;

                        if (!\in_array($file, $owners, true)) {
                            $offenders[] = $file . ':' . $token->line . ' ' . $name;
                        }
                    }
                }
            }
        }

        self::assertSame([], $offenders);
        self::assertCount(\count(self::OWNERS), $seen, 'The scan no longer sees one of the owners: the guard has nothing to check.');
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private function previous(array $tokens, int $index): ?PhpToken
    {
        for ($i = $index - 1; $i >= 0; --$i) {
            if (!$tokens[$i]->isIgnorable()) {
                return $tokens[$i];
            }
        }

        return null;
    }
}
