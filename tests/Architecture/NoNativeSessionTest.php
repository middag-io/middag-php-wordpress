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

use Middag\Framework\Http\Session\HostSessionStorage;
use Middag\WordPress\Http\Session\WpSessionStorage;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageInterface;

/**
 * WordPress has no PHP session, and the library never opens one (WP-013,
 * "The storage").
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoNativeSessionTest extends TestCase
{
    private const array NATIVE = [
        'session_start', 'session_regenerate_id', 'session_destroy', 'session_set_save_handler',
        'session_write_close', 'session_commit', 'session_id', 'session_name', 'session_unset', 'session_reset',
    ];

    #[Test]
    public function wpSessionStorageImplementsTheHostContract(): void
    {
        $class = new ReflectionClass(WpSessionStorage::class);

        self::assertTrue($class->implementsInterface(HostSessionStorage::class));
        self::assertTrue($class->isFinal());
        self::assertFalse($class->getParentClass(), 'it extends no storage, so it reaches no native one');
        self::assertStringContainsString('@api', (string) $class->getDocComment());

        foreach ($class->getInterfaceNames() as $interface) {
            self::assertContains($interface, [HostSessionStorage::class, SessionStorageInterface::class]);
        }
    }

    #[Test]
    public function noSourceFileCallsANativeSessionFunction(): void
    {
        $found = [];

        foreach (SourceTokens::all() as $path => $tokens) {
            foreach ($tokens as $index => $token) {
                $next = SourceTokens::next($tokens, $index);

                if (($token->is(T_STRING) || $token->is(T_NAME_FULLY_QUALIFIED)) && \in_array(ltrim(strtolower($token->text), '\\'), self::NATIVE, true) && $next?->text === '(') {
                    $found[] = $path . ':' . $token->line;
                }

                if ($token->is(T_VARIABLE) && $token->text === '$_SESSION') {
                    $found[] = $path . ':' . $token->line . ' $_SESSION';
                }

                if (($token->is(T_NAME_QUALIFIED) || $token->is(T_NAME_FULLY_QUALIFIED) || $token->is(T_STRING)) && preg_match('/(Native|PhpBridge)SessionStorage$/', $token->text) === 1) {
                    $found[] = $path . ':' . $token->line . ' ' . $token->text;
                }
            }
        }

        self::assertSame([], $found, 'src/ opens no PHP session: WpSessionStorage writes user meta and transients.');
    }
}
