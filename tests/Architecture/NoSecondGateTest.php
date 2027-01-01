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
 * WP-008, rules 1 and 23: the admin registrar decides nothing by itself. It
 * calls no WordPress capability or nonce function and keeps none of the
 * methods of its former gate; the decision is `AccessGate::decide()`. Across
 * `src/`, login, capability and CSRF are decided only by the three ports the
 * gate calls and the seams under them.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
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

    /** The WordPress functions that decide login, a capability or a nonce. */
    private const array HOST_DECISIONS = [
        'current_user_can',
        'current_user_can_for_blog',
        'current_user_can_for_site',
        'user_can',
        'user_can_for_site',
        'author_can',
        'is_user_logged_in',
        'is_super_admin',
        'wp_verify_nonce',
        'check_admin_referer',
        'check_ajax_referer',
        'auth_redirect',
    ];

    /** The library seams over those functions: `Class::method`. */
    private const array SEAM_DECISIONS = [
        'UserSupport::currentUserCan',
        'UserSupport::userCan',
        'CapabilitySupport::userCan',
        'SecuritySupport::verifyNonce',
    ];

    /** The port methods that decide a token: a call outside the gate is a second gate. */
    private const array PORT_DECISIONS = ['isRequestValid', 'isActionLinkValid', 'isTokenValid'];

    /**
     * Where a decision call is the ADR's own, by file: the ports the gate
     * calls, the seams under them, the callback gate's GET action link and
     * the Screen callbacks of rule 24.
     */
    private const array ALLOWED = [
        // The capability port (rule 9).
        'Security/WpCapabilityChecker.php' => ['current_user_can'],
        // The login port (rule 7): is_user_logged_in() and the multisite member check.
        'Http/Auth/WpAuthenticator.php' => ['is_user_logged_in', 'is_super_admin'],
        // The CSRF port (rule 11, WP-004 rule 3).
        'Security/WpNonceVerifier.php' => ['SecuritySupport::verifyNonce'],
        // The seams themselves.
        'Support/SecuritySupport.php' => ['wp_verify_nonce'],
        'Support/UserSupport.php' => ['current_user_can', 'user_can'],
        'Support/CapabilitySupport.php' => ['UserSupport::currentUserCan'],
        // Rule 25: the `_wpnonce` of a GET action link, after the gate granted.
        'Security/WpCallbackGate.php' => ['isActionLinkValid'],
        // Rule 24, Screen: the library's notices to a user with WordPress's plugin capability.
        'Runtime/WpLibraryVersionNotice.php' => ['current_user_can'],
        'Runtime/WpBootFailureNotice.php' => ['current_user_can'],
        'Runtime/WpContainerCacheNotice.php' => ['current_user_can'],
        'Runtime/WpTestSiteNotice.php' => ['current_user_can'],
        'Runtime/WpTransactionFormatNotice.php' => ['current_user_can'],
        'Runtime/WpSiteActivationNotice.php' => ['current_user_can'],
        // Rule 24, User: a place of personal data has no action of the plugin, so the
        // capability of WordPress's privacy tool is asked again.
        'Privacy/PersonalDataPlaces.php' => ['UserSupport::currentUserCan'],
        // Rule 24, Screen: the `sanitize_callback` rechecks the setting's capability.
        'Settings/SettingsRegistrar.php' => ['UserSupport::currentUserCan'],
    ];

    #[Test]
    public function onlyTheFrameworkGateDecidesAccess(): void
    {
        $found = [];
        $allowed = [];

        foreach (SourceTokens::all() as $file => $tokens) {
            foreach ($tokens as $i => $token) {
                if (!$token->is([\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED]) || SourceTokens::next($tokens, $i)?->text !== '(') {
                    continue;
                }

                $name = ltrim(substr((string) strrchr('\\' . $token->text, '\\'), 1), '\\');
                $previous = SourceTokens::previous($tokens, $i);
                $call = null;

                if ($previous?->is(\T_DOUBLE_COLON)) {
                    $colon = $i - 1;

                    while ($tokens[$colon]->isIgnorable()) {
                        --$colon;
                    }

                    $owner = SourceTokens::previous($tokens, $colon);
                    $qualified = ltrim(substr((string) strrchr('\\' . $owner?->text, '\\'), 1), '\\') . '::' . $name;
                    $call = \in_array($qualified, self::SEAM_DECISIONS, true) ? $qualified : null;
                } elseif ($previous?->is([\T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR])) {
                    $call = \in_array($name, self::PORT_DECISIONS, true) ? $name : null;
                } elseif (!$previous?->is([\T_FUNCTION, \T_NEW]) && \in_array(strtolower($name), self::HOST_DECISIONS, true)) {
                    $call = strtolower($name);
                }

                if ($call === null) {
                    continue;
                }

                if (\in_array($call, self::ALLOWED[$file] ?? [], true)) {
                    $allowed[$file . ' ' . $call] = true;

                    continue;
                }

                $found[] = $file . ':' . $token->line . ' ' . $call;
            }
        }

        self::assertSame([], $found, 'login, a capability or CSRF is decided outside the framework gate and its ports (WP-008, rule 1)');

        // The scan sees each port's own call, so it is not blind.
        foreach (['Security/WpCapabilityChecker.php current_user_can', 'Http/Auth/WpAuthenticator.php is_user_logged_in', 'Security/WpNonceVerifier.php SecuritySupport::verifyNonce', 'Support/SecuritySupport.php wp_verify_nonce'] as $seen) {
            self::assertArrayHasKey($seen, $allowed);
        }
    }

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
