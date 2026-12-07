<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Security;

use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Tests\Integration\Http\Fixture\RestFixtureKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WP_Session_Tokens;
use WP_User;

/**
 * WP-008, rules 12 to 14 and 22, over real HTTP on a real WordPress (`php -S`
 * serving the plugin of `RestFixtureKernel`): a cookie REST request needs the
 * `wp_rest` nonce, from `X-WP-Nonce` or `_wpnonce`; without one WordPress
 * demotes it to the logged-out user and the answer is 401; an invalid nonce
 * is refused; a valid nonce from another origin is refused; core's cookie
 * check still runs on a route that opted out of the gate's CSRF step; an
 * anonymous write needs the nonce or the opt-out. The same clauses on the
 * stubs are in `Security\RestNonceTest`.
 *
 * @internal
 */
#[CoversClass(WpRestKernel::class)]
#[CoversClass(WpAuthenticator::class)]
final class RestNonceOverHttpTest extends TestCase
{
    private const string NS = '/' . RestFixtureKernel::COMPONENT . '/v1';

    /** @var null|resource */
    private static $server;

    private static int $port = 0;

    private static int $admin = 0;

    private static int $other = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $admin = get_user_by('login', 'admin');
        self::assertInstanceOf(WP_User::class, $admin);
        self::$admin = $admin->ID;

        foreach (RestFixtureKernel::CAPABILITIES as $capability) {
            $admin->add_cap($capability);
        }

        $other = wp_insert_user(['user_login' => 'rest-nonce-other-' . bin2hex(random_bytes(3)), 'user_pass' => wp_generate_password(24), 'role' => 'subscriber']);
        self::assertIsInt($other);
        self::$other = $other;

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        self::$port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/../Http/Fixture/rest-server.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            [...getenv(), 'WP_ENVIRONMENT_TYPE' => 'local'],
        );
        self::assertIsResource($server);
        self::$server = $server;

        for ($i = 0; $i < 100; ++$i) {
            $probe = @fsockopen('127.0.0.1', self::$port, $errno, $error, 0.1);

            if (\is_resource($probe)) {
                fclose($probe);

                return;
            }

            usleep(50_000);
        }

        throw new RuntimeException('The php -S server of the suite did not start.');
    }

    public static function tearDownAfterClass(): void
    {
        if (\is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }

        self::$server = null;

        $admin = get_user_by('id', self::$admin);

        if ($admin instanceof WP_User) {
            foreach (RestFixtureKernel::CAPABILITIES as $capability) {
                $admin->remove_cap($capability);
            }

            WP_Session_Tokens::get_instance($admin->ID)->destroy_all();
        }

        if (self::$other > 0) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
            WP_Session_Tokens::get_instance(self::$other)->destroy_all();
            wp_delete_user(self::$other);
        }

        parent::tearDownAfterClass();
    }

    protected function tearDown(): void
    {
        unset($_COOKIE[LOGGED_IN_COOKIE]);
        wp_set_current_user(0);
    }

    #[Test]
    public function aCookieRequestNeedsTheWpRestNonce(): void
    {
        $cookie = $this->logIn(self::$admin);

        [$status, $body] = $this->write([$cookie]);
        self::assertSame(401, $status, $body);

        [$status, $body] = $this->write([$cookie, 'X-WP-Nonce: ' . wp_create_nonce('rest-fixture:rest_fixture')]);
        self::assertSame(403, $status, $body);

        [$status, $body] = $this->write([$cookie, 'X-WP-Nonce: ' . wp_create_nonce('wp_rest')]);
        self::assertSame(200, $status, $body);
    }

    #[Test]
    public function theXWpNonceHeaderIsAccepted(): void
    {
        $cookie = $this->logIn(self::$admin);

        [$status, $body] = $this->write([$cookie, 'X-WP-Nonce: ' . wp_create_nonce('wp_rest')]);
        self::assertSame(200, $status, $body);
        self::assertSame('x', json_decode($body, true)['name'] ?? null, $body);
    }

    #[Test]
    public function theWpnonceParameterIsAccepted(): void
    {
        $cookie = $this->logIn(self::$admin);
        $nonce = wp_create_nonce('wp_rest');

        // In the query string.
        [$status, $body] = $this->request('POST', self::NS . '/items', [$cookie, 'Content-Type: application/json'], '{"name":"x"}', '&_wpnonce=' . rawurlencode($nonce));
        self::assertSame(200, $status, $body);

        // In a form body.
        [$status, $body] = $this->request('POST', self::NS . '/items', [$cookie, 'Content-Type: application/x-www-form-urlencoded'], http_build_query(['name' => 'x', '_wpnonce' => $nonce]));
        self::assertSame(200, $status, $body);
    }

    #[Test]
    public function aCookieRequestWithoutANonceIsAnonymous(): void
    {
        $cookie = $this->logIn(self::$admin);

        // A write and a read with a valid login cookie and no nonce are the
        // logged-out user's: 401, never the CSRF answer.
        [$status, $body] = $this->write([$cookie, 'Origin: ' . $this->homeOrigin()]);
        self::assertSame(401, $status, $body);
        self::assertSame('unauthorized', $this->code($body));

        [$status, $body] = $this->request('GET', self::NS . '/items/5', [$cookie]);
        self::assertSame(401, $status, $body);
        self::assertSame('unauthorized', $this->code($body));

        // The same read with the nonce is the user's.
        [$status, $body] = $this->request('GET', self::NS . '/items/5', [$cookie, 'X-WP-Nonce: ' . wp_create_nonce('wp_rest')]);
        self::assertSame(200, $status, $body);
    }

    #[Test]
    public function anInvalidNonceIsRefused(): void
    {
        // The nonce of another user, in their own session.
        $this->logIn(self::$other);
        $foreign = wp_create_nonce('wp_rest');
        $cookie = $this->logIn(self::$admin);

        foreach (['forged' => 'forged', 'another user' => $foreign, 'a page nonce' => wp_create_nonce('rest-fixture:rest_fixture')] as $case => $nonce) {
            [$status, $body] = $this->write([$cookie, 'X-WP-Nonce: ' . $nonce]);
            self::assertSame(403, $status, $case . ': ' . $body);
            self::assertSame('rest_cookie_invalid_nonce', $this->code($body), $case);
        }
    }

    #[Test]
    public function aCrossOriginCookieRequestIsRefused(): void
    {
        $cookie = $this->logIn(self::$admin);
        $nonce = 'X-WP-Nonce: ' . wp_create_nonce('wp_rest');

        foreach (['Origin: https://evil.example.test', 'Referer: https://evil.example.test/form', 'Sec-Fetch-Site: cross-site'] as $header) {
            [$status, $body] = $this->write([$cookie, $nonce, $header]);
            self::assertSame(403, $status, $header . ': ' . $body);
            self::assertSame('csrf_token_mismatch', $this->code($body), $header);
        }

        [$status, $body] = $this->write([$cookie, $nonce, 'Origin: ' . $this->homeOrigin()]);
        self::assertSame(200, $status, $body);
    }

    #[Test]
    public function coreStillChecksTheCookieOnAnOptedOutRoute(): void
    {
        $cookie = $this->logIn(self::$admin);

        // The hook route opted out of the gate's CSRF step, yet WordPress
        // still checks the nonce a cookie caller sends.
        [$status, $body] = $this->request('POST', self::NS . '/hook', [$cookie, 'X-WP-Nonce: forged']);
        self::assertSame(403, $status, $body);
        self::assertSame('rest_cookie_invalid_nonce', $this->code($body));

        // A valid nonce, and no nonce (the caller is then the logged-out user), reach it.
        [$status, $body] = $this->request('POST', self::NS . '/hook', [$cookie, 'X-WP-Nonce: ' . wp_create_nonce('wp_rest')]);
        self::assertSame(200, $status, $body);
        [$status, $body] = $this->request('POST', self::NS . '/hook', [$cookie]);
        self::assertSame(200, $status, $body);
    }

    #[Test]
    public function anAnonymousPostNeedsTheNonceOrTheOptOut(): void
    {
        // A write that needs a login answers the login, for an anonymous caller.
        [$status, $body] = $this->write([]);
        self::assertSame(401, $status, $body);
        self::assertSame('unauthorized', $this->code($body));

        // The opted-out hook takes an anonymous write from any origin.
        [$status, $body] = $this->request('POST', self::NS . '/hook', ['Origin: https://hooks.example.test']);
        self::assertSame(200, $status, $body);
        self::assertSame(['received' => true], json_decode($body, true));
    }

    /**
     * Logs the user in as WordPress does, in this process too, so that
     * `wp_create_nonce()` here makes the nonce of that session; the
     * `Cookie` header of the login.
     */
    private function logIn(int $id): string
    {
        $expiration = time() + DAY_IN_SECONDS;
        $token = WP_Session_Tokens::get_instance($id)->create($expiration);
        $cookie = wp_generate_auth_cookie($id, $expiration, 'logged_in', $token);
        $_COOKIE[LOGGED_IN_COOKIE] = $cookie;
        wp_set_current_user($id);

        return 'Cookie: ' . LOGGED_IN_COOKIE . '=' . rawurlencode($cookie);
    }

    /**
     * @param list<string> $headers
     *
     * @return array{0: int, 1: string}
     */
    private function write(array $headers): array
    {
        return $this->request('POST', self::NS . '/items', [...$headers, 'Content-Type: application/json'], '{"name":"x"}');
    }

    private function homeOrigin(): string
    {
        $parts = wp_parse_url(home_url());
        self::assertIsArray($parts);

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    private function code(string $body): mixed
    {
        $data = json_decode($body, true);

        return \is_array($data) ? ($data['code'] ?? null) : null;
    }

    /**
     * @param list<string> $headers
     *
     * @return array{0: int, 1: string}
     */
    private function request(string $method, string $route, array $headers, string $content = '', string $query = ''): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", ['Host: localhost', ...$headers]),
            'content' => $content,
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 20,
        ]]);
        $body = file_get_contents('http://127.0.0.1:' . self::$port . '/?rest_route=' . rawurlencode($route) . $query, false, $context);
        $lines = \function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : $http_response_header;
        self::assertNotSame([], $lines, 'No response from the php -S server.');

        return [(int) (explode(' ', $lines[0])[1] ?? 0), \is_string($body) ? $body : ''];
    }
}
