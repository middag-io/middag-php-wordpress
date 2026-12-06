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
 * WP-008, rules 1 and 23: the admin registrar decides nothing by itself. It
 * calls no WordPress capability or nonce function and keeps none of the
 * methods of its former gate; the decision is `AccessGate::decide()`.
 *
 * @internal
 */
#[CoversNothing]
final class NoSecondGateTest extends TestCase
{
    /** Functions and members that decide a capability or a nonce on their own. */
    private const array FORBIDDEN = [
        'current_user_can',
        'user_can',
        'wp_verify_nonce',
        'check_admin_referer',
        'check_ajax_referer',
        'currentUserCan',
        'UserSupport',
        'CapabilitySupport',
        'SecuritySupport',
        'userCanAccess',
        'passesCsrf',
        'declaredNonce',
        'rejectCsrf',
    ];

    #[Test]
    public function theAdminRegistrarHasNoAccessCode(): void
    {
        $tokens = PhpToken::tokenize((string) file_get_contents(\dirname(__DIR__, 2) . '/src/Admin/AdminRouteRegistrar.php'));
        $found = [];

        foreach ($tokens as $token) {
            if ($token->is([\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED]) && \in_array(ltrim(substr((string) strrchr('\\' . $token->text, '\\'), 1), '\\'), self::FORBIDDEN, true)) {
                $found[] = $token->text . ':' . $token->line;
            }
        }

        self::assertSame([], $found);
        self::assertStringContainsString('->gate->decide(', (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Admin/AdminRouteRegistrar.php'));
    }

    /**
     * WP-001 and WP-008 rules 16 to 19: the REST entry, its registrars and
     * the controller bases carry no login, capability or nonce step; the REST
     * entry asks the gate.
     */
    #[Test]
    public function theControllerBasesHaveNoAccessCode(): void
    {
        $found = [];

        foreach (['Http/WpRestKernel.php', 'Http/Routing/RestRouteRegistrar.php', 'Http/Routing/RestRouteAttributeRegistrar.php', 'Http/Controller/AbstractWpRestController.php', 'Http/Controller/AbstractWpController.php'] as $file) {
            foreach (PhpToken::tokenize((string) file_get_contents(\dirname(__DIR__, 2) . '/src/' . $file)) as $token) {
                if ($token->is([\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED]) && \in_array(ltrim(substr((string) strrchr('\\' . $token->text, '\\'), 1), '\\'), [...self::FORBIDDEN, 'is_user_logged_in', 'get_current_user_id', 'wp_get_current_user'], true)) {
                    $found[] = $file . ':' . $token->text . ':' . $token->line;
                }
            }
        }

        self::assertSame([], $found);
        self::assertStringContainsString('->gate->decide(', (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Http/WpRestKernel.php'));
    }
}
