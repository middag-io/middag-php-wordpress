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
 * WP-008, rule 24: the closed callback table, over every WordPress callback
 * `src/` registers, found by static analysis ({@see HostCallbackScanner}).
 * A user callback calls `WpCallbackGate` or enters the kernel; a system
 * callback reads no request input and no current user; a hook not on the
 * table is a user callback; the session-token read of `wp_logout` is the
 * one sanctioned request-bound read.
 *
 * @internal
 */
#[CoversNothing]
final class HostCallbackTableTest extends TestCase
{
    private const string SANCTIONED = 'Http/Session/WpSessionHooks.php';

    private static ?HostCallbackScanner $source = null;

    #[Test]
    public function everyUserCallbackCallsTheGate(): void
    {
        $scanner = $this->source();

        self::assertSame([], $scanner->ungated());
        // Every registration is in its seam, a forwarded callback comes
        // through a forwarding seam, and no function registers a user
        // callback the library has no gated seam for.
        self::assertSame([], $scanner->misplaced());

        // The scan sees the user callbacks the library registers itself.
        $users = array_filter($scanner->registrations(), static fn (array $r): bool => $r['class'] === HostCallbackScanner::USER && $r['callback'] !== 'forwarded');
        $hooks = array_values(array_unique(array_column($users, 'hook')));
        sort($hooks);
        self::assertSame(['admin menu page', 'wp_privacy_personal_data_erasers', 'wp_privacy_personal_data_exporters'], $hooks);
    }

    #[Test]
    public function everySystemCallbackReadsNoRequestInput(): void
    {
        $scanner = $this->source();
        $reads = $scanner->reads([HostCallbackScanner::SYSTEM, HostCallbackScanner::SCREEN], ['request']);

        self::assertSame([], array_values(array_filter($reads, static fn (string $read): bool => !self::isSanctioned($read))));

        // The scan reaches the system callbacks of the table.
        $hooks = array_column(array_filter($scanner->registrations(), static fn (array $r): bool => $r['class'] === HostCallbackScanner::SYSTEM), 'hook');

        foreach (['wp_login', 'set_logged_in_cookie', 'wp_logout', 'cron_schedules', 'wp_mail_failed', 'http_api_curl', 'option_page_capability_*'] as $hook) {
            self::assertContains($hook, $hooks);
        }
    }

    #[Test]
    public function noSystemCallbackReadsTheCurrentUser(): void
    {
        self::assertSame([], $this->source()->reads([HostCallbackScanner::SYSTEM], ['user']));
    }

    #[Test]
    public function aHookNotOnTheTableIsAUserCallback(): void
    {
        foreach (['the_content', 'init', 'pre_get_posts', 'rest_prepare_post', 'wp_head', '?', 'admin_post_acme', 'wp_ajax_nopriv_acme'] as $hook) {
            self::assertSame(HostCallbackScanner::USER, HostCallbackScanner::classify($hook), $hook);
        }

        $scanner = new HostCallbackScanner(['Acme/Hooks.php' => <<<'PHP'
            <?php
            namespace Acme;

            use Middag\WordPress\Security\WpCallbackGate;
            use Middag\WordPress\Http\WpSurface;
            use Middag\WordPress\Support\HookSupport;

            final class Hooks
            {
                public function __construct(private WpCallbackGate $gate, private string $name) {}

                public function register(): void
                {
                    HookSupport::addFilter('the_content', static fn (string $content): string => $content . get_option('acme'));
                    HookSupport::addFilter('acme_' . $this->name, $this->render(...));
                    HookSupport::addFilter('wp_head', function (): void {
                        if ($this->gate->isGranted(Hooks::class, 'head', WpSurface::Front)) {
                            echo 'x';
                        }
                    });
                    HookSupport::addAction('wp_login', fn () => $_COOKIE['acme'] ?? get_current_user_id());
                    register_block_type('acme/box', ['render_callback' => fn () => '']);
                }

                public function render(string $value): string
                {
                    return $value;
                }
            }
            PHP]);

        $ungated = $scanner->ungated();
        self::assertCount(2, $ungated, implode("\n", $ungated));
        self::assertStringContainsString('"the_content"', $ungated[0]);
        self::assertStringContainsString('"acme_*"', $ungated[1]);
        self::assertSame(['Acme/Hooks.php:22 (Acme\Hooks::register) calls register_block_type(), a user callback the library has no gated seam for'], $scanner->misplaced());
        self::assertSame(['Acme/Hooks.php:21 (Acme\Hooks::register) "wp_login": $_COOKIE @ Acme/Hooks.php:21'], $scanner->reads([HostCallbackScanner::SYSTEM], ['request']));
        self::assertSame(['Acme/Hooks.php:21 (Acme\Hooks::register) "wp_login": get_current_user_id() @ Acme/Hooks.php:21'], $scanner->reads([HostCallbackScanner::SYSTEM], ['user']));
    }

    #[Test]
    public function theSessionTokenReadIsTheOnlySanctionedRead(): void
    {
        $scanner = $this->source();
        $reads = $scanner->sessionTokenReads([HostCallbackScanner::SYSTEM, HostCallbackScanner::SCREEN]);

        self::assertCount(1, $reads);
        self::assertSame('wp_logout', $reads[0]['hook']);
        self::assertStringStartsWith(self::SANCTIONED . ':', $reads[0]['where']);
        // It names the session to destroy and feeds no decision.
        self::assertSame('destroyLoggedIn', $reads[0]['argumentOf']);

        $sanctioned = array_filter($scanner->reads([HostCallbackScanner::SYSTEM, HostCallbackScanner::SCREEN], ['request']), self::isSanctioned(...));
        self::assertCount(1, $sanctioned);
    }

    private function source(): HostCallbackScanner
    {
        return self::$source ??= HostCallbackScanner::source();
    }

    private static function isSanctioned(string $read): bool
    {
        return str_starts_with($read, self::SANCTIONED . ':') && str_contains($read, '"wp_logout": wp_get_session_token() @ ' . self::SANCTIONED . ':');
    }
}
