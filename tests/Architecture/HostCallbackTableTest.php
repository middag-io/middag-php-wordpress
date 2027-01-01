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

use Middag\WordPress\Bus\WpRecurringScheduler;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-008, rule 24: the closed callback table, over every WordPress callback
 * `src/` registers, found by static analysis ({@see HostCallbackScanner}).
 * A user callback calls `WpCallbackGate` or enters the kernel; a system
 * callback reads no request input and no current user; a hook not on the
 * table is a user callback; the session-token read of `wp_logout` and the
 * read of the cookie of a visitor at a login are the two sanctioned
 * request-bound reads, and the recurring tick's save of the
 * user it restores after dispatching with user 0 the one sanctioned user
 * read.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class HostCallbackTableTest extends TestCase
{
    private const string SANCTIONED = 'Http/Session/WpSessionHooks.php';

    private const string SANCTIONED_COOKIE = 'Http/Session/WpSessionCookie.php';

    private const string SANCTIONED_USER = 'Bus/WpRecurringScheduler.php';

    private static ?HostCallbackScanner $source = null;

    #[Test]
    public function everyUserCallbackCallsTheGate(): void
    {
        $scanner = $this->source();

        // The plugin that did not boot has no gate, and its callback only refuses.
        self::assertSame([], array_values(array_filter($scanner->ungated(), static fn (string $finding): bool => !str_starts_with($finding, 'Runtime/WpBootFailurePrivacy.php'))));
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

        foreach (['wp_login', 'set_logged_in_cookie', 'wp_logout', 'cron_schedules', 'wp_mail_failed', 'query', 'option_page_capability_*', '*_messenger_envelope', '*_recurring_*', 'action_scheduler_before_execute', 'action_scheduler_failed_execution', 'action_scheduler_unexpected_shutdown', 'action_scheduler_failed_action', 'action_scheduler_before_process_queue', 'wp_initialize_site', 'wp_uninitialize_site', 'wpmu_drop_tables', 'shutdown'] as $hook) {
            self::assertContains($hook, $hooks);
        }
    }

    #[Test]
    public function noSystemCallbackReadsTheCurrentUser(): void
    {
        $reads = $this->source()->reads([HostCallbackScanner::SYSTEM], ['user']);

        self::assertSame([], array_values(array_filter($reads, static fn (string $read): bool => !self::isSanctionedUserRead($read))));
        // The tick saves the user only to restore it after it dispatched
        // with user 0 (WP-010, rule 28), and reads it nowhere else.
        self::assertCount(1, array_filter($reads, self::isSanctionedUserRead(...)));
    }

    /** The end of the request is of the entries, and of the one piece of plumbing that clears the cache there. */
    #[Test]
    public function theEndOfTheRequestIsASystemCallbackInOneClassOnly(): void
    {
        $code = static fn (string $class, string $body): string => "<?php\nnamespace Middag\\WordPress\\Database;\nuse Middag\\WordPress\\Support\\HookSupport;\nfinal class {$class}\n{\n    public function keep(): void { HookSupport::addAction('shutdown', static function (): void { {$body} }); }\n}\n";

        self::assertSame([], (new HostCallbackScanner(['Database/LateClearings.php' => $code('LateClearings', '')]))->misplaced());
        self::assertCount(1, (new HostCallbackScanner(['Database/Another.php' => $code('Another', '')]))->misplaced());
        self::assertCount(1, (new HostCallbackScanner(['Database/LateClearings.php' => $code('LateClearings', "\$_GET['a'];")]))->reads([HostCallbackScanner::SYSTEM], ['request']));
        self::assertCount(1, (new HostCallbackScanner(['Database/LateClearings.php' => $code('LateClearings', 'get_current_user_id();')]))->reads([HostCallbackScanner::SYSTEM], ['user']));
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
    public function theScanSeesThroughIndirection(): void
    {
        $scanner = new HostCallbackScanner(['Acme/Indirect.php' => <<<'PHP'
            <?php
            namespace Acme;

            use Middag\WordPress\Security\WpCallbackGate;
            use Middag\WordPress\Http\WpSurface;
            use Middag\WordPress\Support\HookSupport;
            use Middag\WordPress\Support\PostTypeSupport;

            interface Store
            {
                public function read(): array;
            }

            final class RequestStore implements Store
            {
                public function read(): array
                {
                    return ['every' => $_GET['every'] ?? 60];
                }
            }

            final class Indirect
            {
                public function __construct(private WpCallbackGate $gate, private Store $store) {}

                public function register(): void
                {
                    HookSupport::addFilter('the_title', function (string $title): string {
                        $this->gate->isGranted(Indirect::class, 'title', WpSurface::Front);

                        return $title . get_option('secret');
                    });
                    HookSupport::addFilter('cron_schedules', fn (array $schedules): array => $schedules + $this->store->read());
                    \call_user_func('add_filter', 'the_excerpt', static fn (string $e): string => $e);
                    $f = 'add_action';
                    $f('wp_head', static function (): void {});
                    wp_register_ability('acme/do', ['execute_callback' => static fn () => true]);
                    register_block_bindings_source('acme/src', ['get_value_callback' => static fn () => '']);
                    add_feed('acme', static function (): void {});
                    PostTypeSupport::registerPostType('acme', ['register_meta_box_cb' => static function (): void {}]);
                    PostTypeSupport::registerTaxonomy('acme_tag', 'acme', $this->taxonomyArgs());
                    PostTypeSupport::registerPostType('acme_plain', ['public' => false]);
                    register_post_type('acme_raw', []);
                }

                private function taxonomyArgs(): array
                {
                    return ['public' => false];
                }
            }
            PHP]);

        // A gate call whose answer is dropped gates nothing.
        $ungated = $scanner->ungated();
        self::assertCount(2, $ungated, implode("\n", $ungated));
        self::assertStringContainsString('"the_title"', $ungated[0]);
        self::assertStringContainsString('"post type meta box"', $ungated[1]);

        // A raw registration through call_user_func() or a variable function,
        // the registration functions with no gated seam, a raw
        // register_post_type(), and a meta box callback the caller's
        // definition gives outside a forwarding seam.
        $misplaced = implode("\n", $scanner->misplaced());
        foreach (['calls add_filter() outside', 'calls add_action() outside', 'calls wp_register_ability()', 'calls register_block_bindings_source()', 'calls add_feed()', 'calls register_post_type() outside', '"taxonomy meta box" outside the forwarding seams'] as $finding) {
            self::assertStringContainsString($finding, $misplaced);
        }
        self::assertCount(7, $scanner->misplaced(), $misplaced);

        // A system callback reads the request behind an interface-typed property.
        self::assertSame(['Acme/Indirect.php:33 (Acme\Indirect::register) "cron_schedules": $_GET @ Acme/Indirect.php:18'], $scanner->reads([HostCallbackScanner::SYSTEM], ['request']));
    }

    #[Test]
    public function theSessionTokenAndTheCookieOfAVisitorAreTheOnlySanctionedReads(): void
    {
        $scanner = $this->source();
        $reads = $scanner->sessionTokenReads([HostCallbackScanner::SYSTEM, HostCallbackScanner::SCREEN]);

        self::assertCount(1, $reads);
        self::assertSame('wp_logout', $reads[0]['hook']);
        self::assertStringStartsWith(self::SANCTIONED . ':', $reads[0]['where']);
        // It names the session to destroy and feeds no decision.
        self::assertSame('destroyLoggedIn', $reads[0]['argumentOf']);

        $sanctioned = array_filter($scanner->reads([HostCallbackScanner::SYSTEM, HostCallbackScanner::SCREEN], ['request']), self::isSanctioned(...));
        self::assertCount(3, $sanctioned, 'the token at wp_logout, and the cookie at each of the two hooks of a login');
        self::assertCount(1, array_unique(array_map(static fn (string $read): string => explode(' @ ', $read)[1], array_filter($sanctioned, static fn (string $read): bool => str_contains($read, '$_COOKIE')))), 'the cookie is read in one line');
    }

    private function source(): HostCallbackScanner
    {
        return self::$source ??= HostCallbackScanner::source();
    }

    private static function isSanctionedUserRead(string $read): bool
    {
        return str_starts_with($read, self::SANCTIONED_USER . ':') && str_contains($read, '(' . WpRecurringScheduler::class . '::register) "*_recurring_*": get_current_user_id() @ ' . self::SANCTIONED_USER . ':');
    }

    private static function isSanctioned(string $read): bool
    {
        if (!str_starts_with($read, self::SANCTIONED . ':')) {
            return false;
        }

        return str_contains($read, '"wp_logout": wp_get_session_token() @ ' . self::SANCTIONED . ':')
            || str_contains($read, '"wp_login": $_COOKIE @ ' . self::SANCTIONED_COOKIE . ':')
            || str_contains($read, '"set_logged_in_cookie": $_COOKIE @ ' . self::SANCTIONED_COOKIE . ':');
    }
}
