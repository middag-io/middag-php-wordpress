<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Security;

use Closure;
use InvalidArgumentException;
use LogicException;
use Middag\Framework\Http\Security\AccessOutcome;
use Middag\WordPress\Exception\WordPressAdapterException;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Security\WpCallbackGate;
use Middag\WordPress\Security\WpNonceVerifier;
use Middag\WordPress\Tests\Http\Routing\FrontEntryTestCase;
use Middag\WordPress\Tests\Runtime\Fixture\FrontKernel;
use Middag\WordPress\Tests\Security\Fixture\CallbackActions;
use PHPUnit\Framework\Attributes\Test;
use WP_Error;
use WpDieSignal;

/**
 * WP-008 rules 24 and 25: a WordPress callback outside the kernel runs its
 * body only when the kernel's gate grants its named domain action, on the
 * request the factory builds. `admin_post_*` and `wp_ajax_*` fire for any
 * method, so the callback lists the methods it accepts; a GET action link
 * carries the nonce of its token id; a callback that only returns a value
 * returns its empty value on a refusal.
 *
 * The gate is the one the plugin's compiled container holds.
 *
 * @internal
 */
final class WpCallbackGateTest extends FrontEntryTestCase
{
    /** @var list<string> each callback body that ran */
    private array $ran = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->ran = [];
        $this->boot();
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wp_rest_application_password_status'], $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']);
        parent::tearDown();
    }

    #[Test]
    public function aForgedGetToAnAdminPostHandlerDoesNothing(): void
    {
        $this->logIn('orders.view');
        $this->handle('admin_post_acme_approve', fn (): null => $this->gate()->enforce(CallbackActions::class, 'approve', WpSurface::Admin, ['POST']));

        // A GET link to the handler that accepts POST: from an image tag or a
        // link on another site, with the nonce, or with a method override.
        self::assertSame(405, $this->fire('admin_post_acme_approve', 'GET'));
        self::assertSame(405, $this->fire('admin_post_acme_approve', 'GET', ['_wpnonce' => $this->nonce()]));
        self::assertSame(405, $this->fire('admin_post_acme_approve', 'GET', [], [], ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'POST']));
        // A POST without the nonce, or from another origin.
        self::assertSame(403, $this->fire('admin_post_acme_approve', 'POST', [], [], ['HTTP_ORIGIN' => 'https://example.test']));
        self::assertSame(403, $this->fire('admin_post_acme_approve', 'POST', [], ['_wpnonce' => $this->nonce()], ['HTTP_ORIGIN' => 'https://evil.example']));
        self::assertSame([], $this->ran);

        self::assertNull($this->fire('admin_post_acme_approve', 'POST', [], ['_wpnonce' => $this->nonce()], ['HTTP_ORIGIN' => 'https://example.test']));
        self::assertSame(['admin_post_acme_approve'], $this->ran);
    }

    #[Test]
    public function aGetActionLinkNeedsItsNonce(): void
    {
        $this->logIn('orders.view');
        $this->handle('admin_post_acme_approve_link', fn (): null => $this->gate()->enforce(CallbackActions::class, 'approveLink', WpSurface::Admin, ['GET'], nonceOnSafeMethod: true));

        $link = $this->verifier()->actionUrl('https://example.test/wp-admin/admin-post.php?action=acme_approve_link', 'approve-link');
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        self::assertSame('acme_approve_link', $query['action'] ?? null);
        self::assertSame(wp_create_nonce(FrontKernel::COMPONENT . ':approve-link'), $query['_wpnonce'] ?? null);

        self::assertSame(403, $this->fire('admin_post_acme_approve_link', 'GET'));
        // The nonce of another token id, of the bare id, of REST, or in the body.
        self::assertSame(403, $this->fire('admin_post_acme_approve_link', 'GET', ['_wpnonce' => $this->nonce()]));
        self::assertSame(403, $this->fire('admin_post_acme_approve_link', 'GET', ['_wpnonce' => wp_create_nonce('approve-link')]));
        self::assertSame(403, $this->fire('admin_post_acme_approve_link', 'GET', ['_wpnonce' => wp_create_nonce('wp_rest')]));
        self::assertSame(403, $this->fire('admin_post_acme_approve_link', 'GET', [], [], ['HTTP_X_WP_NONCE' => (string) $query['_wpnonce']]));
        self::assertSame(403, $this->fire('admin_post_acme_approve_link', 'GET', ['action' => 'acme_approve_link'], ['_wpnonce' => (string) $query['_wpnonce']]));
        self::assertSame([], $this->ran);

        self::assertNull($this->fire('admin_post_acme_approve_link', 'GET', ['action' => 'acme_approve_link', '_wpnonce' => (string) $query['_wpnonce']]));
        self::assertSame(['admin_post_acme_approve_link'], $this->ran);

        // Without nonceOnSafeMethod a GET needs no nonce: CSRF does not apply to it.
        self::assertSame(AccessOutcome::Granted, $this->decide('approveLink', 'GET', ['GET'], nonceOnSafeMethod: false));
        self::assertSame(AccessOutcome::CsrfRejected, $this->decide('approveLink', 'GET', ['GET'], nonceOnSafeMethod: true));
    }

    #[Test]
    public function aSafeMethodInTheListMustSayWhetherItNeedsTheLinkNonce(): void
    {
        $this->logIn('orders.view');
        $this->globals('GET');

        // An action that checks CSRF, a list with a safe method and no
        // choice: an image tag on another site could run it.
        foreach ([['GET'], ['GET', 'POST'], ['head'], ['OPTIONS']] as $methods) {
            try {
                $this->gate()->enforce(CallbackActions::class, 'approve', WpSurface::Admin, $methods);
                self::fail('enforce() accepted a safe method without nonceOnSafeMethod: ' . implode(',', $methods));
            } catch (LogicException $logicException) {
                self::assertStringContainsString('nonceOnSafeMethod', $logicException->getMessage());
            }

            try {
                $this->gate()->decide(CallbackActions::class, 'approve', WpSurface::Admin, $methods);
                self::fail('decide() accepted a safe method without nonceOnSafeMethod: ' . implode(',', $methods));
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        self::assertSame([], $this->ran);

        // The explicit choice, a list of unsafe methods, or an action exempt
        // from CSRF needs none.
        self::assertSame(AccessOutcome::CsrfRejected, $this->decide('approve', 'GET', ['GET', 'POST'], nonceOnSafeMethod: true));
        self::assertSame(AccessOutcome::Granted, $this->decide('approve', 'GET', ['GET'], nonceOnSafeMethod: false));
        self::assertSame(AccessOutcome::CsrfRejected, $this->decide('approve', 'POST', ['POST']));
        self::assertSame(AccessOutcome::Granted, $this->decide('exemptRead', 'GET', ['GET']));
    }

    #[Test]
    public function enforceEndsWithWpDie401403Or405(): void
    {
        $this->handle('admin_post_acme_approve', fn (): null => $this->gate()->enforce(CallbackActions::class, 'approve', WpSurface::Admin, ['POST']));
        $post = [[], ['_wpnonce' => $this->nonce()], ['HTTP_ORIGIN' => 'https://example.test']];

        self::assertSame(401, $this->fire('admin_post_acme_approve', 'POST', ...$post));

        $this->logIn();
        self::assertSame(403, $this->fire('admin_post_acme_approve', 'POST', ...$post));
        self::assertSame(405, $this->fire('admin_post_acme_approve', 'PUT', ...$post));

        // An unknown host state is the 500 of a failure, never a refusal.
        $this->logIn('orders.view');
        $GLOBALS['wp_rest_application_password_status'] = new WP_Error('acme_token_revoked', 'Revoked.');
        self::assertSame(500, $this->fire('admin_post_acme_approve', 'POST', ...$post));

        // decide() has no outcome for it: it throws, and the caller fails closed.
        try {
            $this->gate()->decide(CallbackActions::class, 'approve', WpSurface::Admin, ['POST']);
            self::fail('decide() answered an outcome under an unknown host state.');
        } catch (WordPressAdapterException) {
            $this->addToAssertionCount(1);
        }

        unset($GLOBALS['wp_rest_application_password_status']);

        self::assertSame([], $this->ran);
        self::assertNull($this->fire('admin_post_acme_approve', 'POST', ...$post));
    }

    /**
     * PHP gives no field of such a form, so the nonce is missing too.
     */
    #[Test]
    public function aFormOverTheLimitOfPhpIsA413AndNotAnExpiredLink(): void
    {
        $this->logIn('orders.view');
        $this->handle('admin_post_acme_approve', fn (): null => $this->gate()->enforce(CallbackActions::class, 'approve', WpSurface::Admin, ['POST']));
        $limit = ini_parse_quantity((string) \ini_get('post_max_size'));

        try {
            foreach ([[$limit + 1, 413], [$limit, 403]] as [$length, $status]) {
                self::assertSame($status, $this->fire('admin_post_acme_approve', 'POST', [], [], ['HTTP_ORIGIN' => 'https://example.test', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'CONTENT_LENGTH' => (string) $length]));
            }
        } finally {
            unset($_SERVER['CONTENT_TYPE'], $_SERVER['CONTENT_LENGTH']);
        }

        self::assertSame([], $this->ran);
    }

    #[Test]
    public function aMethodOutsideTheListIs405(): void
    {
        // Refused before the gate: a caller who is not logged in gets the
        // method answer, not a login answer.
        self::assertSame(AccessOutcome::CsrfRejected, $this->decide('approve', 'GET', ['POST'], loggedIn: false));
        self::assertSame(AccessOutcome::LoginRequired, $this->decide('approve', 'POST', ['post'], loggedIn: false));

        // The real method decides, not an override of it.
        $this->logIn('orders.view');
        $this->handle('admin_post_acme_approve', fn (): null => $this->gate()->enforce(CallbackActions::class, 'approve', WpSurface::Admin, ['POST']));
        self::assertNull($this->fire('admin_post_acme_approve', 'POST', [], ['_wpnonce' => $this->nonce()], ['HTTP_ORIGIN' => 'https://example.test', 'HTTP_X_HTTP_METHOD_OVERRIDE' => 'PUT']));
        self::assertSame(['admin_post_acme_approve'], $this->ran);

        $this->handle('wp_ajax_nopriv_acme_badge', fn (): null => $this->gate()->enforce(CallbackActions::class, 'badge', WpSurface::Admin, ['GET', 'HEAD'], nonceOnSafeMethod: false));
        self::assertSame(405, $this->fire('wp_ajax_nopriv_acme_badge', 'POST'));
        self::assertNull($this->fire('wp_ajax_nopriv_acme_badge', 'HEAD'));
    }

    #[Test]
    public function adminPostAndAjaxHandlersAreGated(): void
    {
        foreach (['admin_post_acme_approve', 'admin_post_nopriv_acme_approve', 'wp_ajax_acme_approve', 'wp_ajax_nopriv_acme_approve'] as $hook) {
            $this->handle($hook, fn (): null => $this->gate()->enforce(CallbackActions::class, 'approve', WpSurface::Admin, ['POST']));
        }

        $post = [[], ['_wpnonce' => $this->nonce()], ['HTTP_ORIGIN' => 'https://example.test']];

        foreach (['admin_post_nopriv_acme_approve', 'wp_ajax_nopriv_acme_approve'] as $hook) {
            self::assertSame(401, $this->fire($hook, 'POST', ...$post), $hook);
        }

        $this->logIn();

        foreach (['admin_post_acme_approve', 'wp_ajax_acme_approve'] as $hook) {
            self::assertSame(403, $this->fire($hook, 'POST', ...$post), $hook);
        }

        self::assertSame([], $this->ran);
    }

    #[Test]
    public function isGrantedServesAReturningCallback(): void
    {
        $block = fn (): string => $this->gate()->isGranted(CallbackActions::class, 'approve', WpSurface::Front) ? '<p>orders</p>' : '';

        self::assertSame('', $block());
        $this->logIn();
        self::assertSame('', $block());
        $this->logIn('orders.view');
        self::assertSame('<p>orders</p>', $block());

        // A public action is granted to anyone.
        $GLOBALS['__wp_test_logged_in'] = false;
        $GLOBALS['__wp_test_user_id'] = 0;
        self::assertTrue($this->gate()->isGranted(CallbackActions::class, 'badge', WpSurface::Front));

        // Even a public action answers false under an unknown host state.
        $GLOBALS['wp_rest_application_password_status'] = new WP_Error('acme_token_revoked', 'Revoked.');
        self::assertFalse($this->gate()->isGranted(CallbackActions::class, 'badge', WpSurface::Front));
    }

    #[Test]
    public function aShortcodeReturnsAnEmptyStringOnRefusal(): void
    {
        $shortcode = fn (): string => $this->gate()->isGranted(new CallbackActions(), 'approve', WpSurface::Front) ? 'secret order data' : '';

        self::assertSame('', $shortcode());

        // An unknown host state refuses, logged, without a throw.
        $this->logIn('orders.view');
        $GLOBALS['wp_rest_application_password_status'] = new WP_Error('acme_token_revoked', 'Revoked.');
        self::assertSame('', $shortcode());
        unset($GLOBALS['wp_rest_application_password_status']);

        self::assertSame('secret order data', $shortcode());
    }

    #[Test]
    public function aFilterReturnsItsInputOnRefusal(): void
    {
        $filter = fn (string $content): string => $this->gate()->isGranted(CallbackActions::class, 'approve', WpSurface::Front) ? $content . '<aside>orders</aside>' : $content;

        self::assertSame('<p>post</p>', $filter('<p>post</p>'));
        $this->logIn('orders.view');
        self::assertSame('<p>post</p><aside>orders</aside>', $filter('<p>post</p>'));
    }

    #[Test]
    public function isGrantedRunsNoCsrfStep(): void
    {
        $this->logIn('orders.view');
        // A POST of another form, from another origin, without a nonce.
        $this->globals('POST', [], ['name' => 'x'], ['HTTP_ORIGIN' => 'https://evil.example']);

        self::assertTrue($this->gate()->isGranted(CallbackActions::class, 'approve', WpSurface::Front));
        self::assertSame(AccessOutcome::CsrfRejected, $this->gate()->decide(CallbackActions::class, 'approve', WpSurface::Front, ['POST']));
    }

    #[Test]
    public function aLoginOnlyRequirementIsRefused(): void
    {
        $this->logIn('orders.view');
        $this->globals('POST', [], ['_wpnonce' => $this->nonce()], ['HTTP_ORIGIN' => 'https://example.test']);

        $calls = [
            'decide' => fn (): mixed => $this->gate()->decide(CallbackActions::class, 'loginOnly', WpSurface::Admin, ['POST']),
            'enforce' => fn (): mixed => $this->gate()->enforce(CallbackActions::class, 'loginOnly', WpSurface::Admin, ['POST']),
            'isGranted' => fn (): mixed => $this->gate()->isGranted(CallbackActions::class, 'loginOnly', WpSurface::Front),
        ];

        foreach ($calls as $name => $call) {
            try {
                $call();
                self::fail($name . '() accepted a login-only action.');
            } catch (LogicException $logicException) {
                self::assertStringContainsString(CallbackActions::class . '::loginOnly() requires login and declares no capability', $logicException->getMessage(), $name);
            }
        }
    }

    #[Test]
    public function theCallbackGateDecidesNoRestRequestAndNeedsAMethod(): void
    {
        foreach ([fn (): mixed => $this->gate()->isGranted(CallbackActions::class, 'approve', WpSurface::Rest), fn (): mixed => $this->gate()->decide(CallbackActions::class, 'approve', WpSurface::Admin, [])] as $call) {
            try {
                $call();
                self::fail('The call was accepted.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function gate(): WpCallbackGate
    {
        $gate = FrontKernel::get(WpCallbackGate::class);
        self::assertInstanceOf(WpCallbackGate::class, $gate);

        return $gate;
    }

    private function verifier(): WpNonceVerifier
    {
        $gate = $this->gate();
        $verifier = (fn (): WpNonceVerifier => $this->nonces)->call($gate);
        self::assertInstanceOf(WpNonceVerifier::class, $verifier);

        return $verifier;
    }

    /**
     * Hook a callback whose body runs after its gate call returned.
     *
     * @param Closure(): null $gate
     */
    private function handle(string $hook, Closure $gate): void
    {
        add_action($hook, function () use ($gate, $hook): void {
            $gate();
            $this->ran[] = $hook;
        });
    }

    /**
     * Fire a handler hook for a request, as `admin-post.php` and
     * `admin-ajax.php` do for any method: the status of `wp_die()`, or null
     * when the handler returned.
     *
     * @param array<string, string> $query
     * @param array<string, string> $post
     * @param array<string, string> $server
     */
    private function fire(string $hook, string $method, array $query = [], array $post = [], array $server = []): ?int
    {
        $this->globals($method, $query, $post, $server);

        try {
            do_action($hook);
        } catch (WpDieSignal $wpDieSignal) {
            $status = $wpDieSignal->wpArgs['response'] ?? null;

            return \is_int($status) ? $status : -1;
        } finally {
            unset($_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'], $_SERVER['HTTP_X_WP_NONCE']);
        }

        return null;
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $post
     * @param array<string, string> $server
     */
    private function globals(string $method, array $query = [], array $post = [], array $server = []): void
    {
        $_GET = $query;
        $_POST = $post;
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['SCRIPT_NAME'] = '/wp-admin/admin-post.php';
        $_SERVER['REQUEST_URI'] = '/wp-admin/admin-post.php' . ($query === [] ? '' : '?' . http_build_query($query));

        foreach ($server as $key => $value) {
            $_SERVER[$key] = $value;
        }
    }

    /**
     * @param list<string> $methods
     */
    private function decide(string $action, string $method, array $methods, ?bool $nonceOnSafeMethod = null, bool $loggedIn = true): AccessOutcome
    {
        if ($loggedIn) {
            $this->logIn('orders.view');
        }

        $this->globals($method);

        return $this->gate()->decide(CallbackActions::class, $action, WpSurface::Admin, $methods, $nonceOnSafeMethod);
    }
}
