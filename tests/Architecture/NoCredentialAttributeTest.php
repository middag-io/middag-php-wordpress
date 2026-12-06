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

use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

require_once __DIR__ . '/../stubs/wp-request-stubs.php';

/**
 * Architecture guard: the request factory does not classify the credential. It
 * sets exactly the two attributes it documents, both from WordPress state, and
 * no class of the package models a credential.
 *
 * @internal
 */
#[CoversNothing]
final class NoCredentialAttributeTest extends TestCase
{
    #[Test]
    public function theFactorySetsNoCredentialAttribute(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Http/WpRequestFactory.php');

        // Only the two documented attribute names exist on the class.
        $constants = array_filter(
            (new ReflectionClass(WpRequestFactory::class))->getConstants(),
            static fn (mixed $value): bool => is_string($value) && str_starts_with($value, '_middaglib_wp_'),
        );
        self::assertEqualsCanonicalizing(['_middaglib_wp_surface', '_middaglib_wp_rest_request'], array_values($constants));

        // Source guard: no credential vocabulary in the factory's code
        // (comments and docblocks may say that it does not classify one).
        $code = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        // The one use of the authenticator: hand it every request the factory
        // built (WP-008, rule 7), which classifies nothing.
        self::assertSame(2, substr_count($code, '$this->authenticator?->adopt('));
        $code = str_replace(['use Middag\WordPress\Http\Auth\WpAuthenticator;', 'private ?WpAuthenticator $authenticator = null', '$this->authenticator?->adopt('], '', $code);

        self::assertDoesNotMatchRegularExpression('/credential|authenticat|stateless|bearer|nonce|token/i', $code);

        // Behaviour guard: a request carrying credential-looking client input
        // gets no attribute beyond the surface for any surface.
        $saved = [$_GET, $_POST, $_COOKIE, $_SERVER, $GLOBALS['__wp_test_options'] ?? null, $GLOBALS['__wp_test_did_action'] ?? null];
        $_GET = ['_wpnonce' => 'n'];
        $_POST = [];
        $_COOKIE = ['wordpress_logged_in_x' => 'v'];
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'HTTP_AUTHORIZATION' => 'Bearer abc'];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];

        try {
            foreach (WpSurface::cases() as $surface) {
                $request = (new WpRequestFactory())->fromGlobals($surface);

                self::assertSame(['_middaglib_wp_surface'], array_keys($request->attributes->all()));
            }
        } finally {
            [$_GET, $_POST, $_COOKIE, $_SERVER, $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_did_action']] = $saved;
        }
    }
}
