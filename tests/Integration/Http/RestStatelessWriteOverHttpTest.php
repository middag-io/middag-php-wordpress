<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http;

use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\Session\WpSessionCookie;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Tests\Integration\Http\Fixture\RestFixtureKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WP_Application_Passwords;
use WP_User;

/**
 * WP-004 rule 7 and WP-008 rule 14, over real HTTP: a write authenticated by
 * an application password, or by a bearer token that the product's
 * `bearerTokenCheck` confirms, with no login cookie and no `X-WP-Nonce`, is
 * stateless and needs no nonce, because the host session storage of WP-013
 * reports no session for it and the CSRF check asks the verifier's stateless
 * hook. The exemption is narrow: the capability still applies, a browser
 * header naming another origin is still refused, a login cookie keeps the
 * request cookie-based whatever `Authorization` header comes with it, and
 * the product's own session cookie neither opens a session nor makes the
 * request cookie-based.
 *
 * @internal
 */
#[CoversClass(WpRestKernel::class)]
#[CoversClass(WpAuthenticator::class)]
#[CoversClass(WpSessionStorage::class)]
final class RestStatelessWriteOverHttpTest extends TestCase
{
    private const string NS = '/' . RestFixtureKernel::COMPONENT . '/v1';

    /** @var null|resource */
    private static $server;

    private static int $port = 0;

    private static string $password = '';

    private static string $uuid = '';

    private static int $plainUser = 0;

    private static string $plainPassword = '';

    private static string $bearerToken = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $admin = get_user_by('login', 'admin');
        self::assertInstanceOf(WP_User::class, $admin);

        foreach (RestFixtureKernel::CAPABILITIES as $capability) {
            $admin->add_cap($capability);
        }

        [$password, $item] = WP_Application_Passwords::create_new_application_password($admin->ID, ['name' => 'stateless-write-suite']);
        self::$password = $password;
        self::$uuid = $item['uuid'];

        // A user with no capability of the product, with a password of their own.
        $plain = wp_insert_user(['user_login' => 'stateless-plain-' . bin2hex(random_bytes(3)), 'user_pass' => wp_generate_password(24), 'role' => 'subscriber']);
        self::assertIsInt($plain);
        self::$plainUser = $plain;
        [self::$plainPassword] = WP_Application_Passwords::create_new_application_password($plain, ['name' => 'stateless-write-suite']);

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        self::$port = (int) substr($name, (int) strrpos($name, ':') + 1);

        // The token the fixture's token plugin accepts (rest-server.php).
        self::$bearerToken = bin2hex(random_bytes(16));

        // Application passwords need HTTPS or a local environment.
        $server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/Fixture/rest-server.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            [...getenv(), 'WP_ENVIRONMENT_TYPE' => 'local', RestFixtureKernel::BEARER_TOKEN_ENV => self::$bearerToken],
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

        $admin = get_user_by('login', 'admin');

        if ($admin instanceof WP_User) {
            foreach (RestFixtureKernel::CAPABILITIES as $capability) {
                $admin->remove_cap($capability);
            }

            if (self::$uuid !== '') {
                WP_Application_Passwords::delete_application_password($admin->ID, self::$uuid);
            }
        }

        if (self::$plainUser > 0) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
            wp_delete_user(self::$plainUser);
        }

        parent::tearDownAfterClass();
    }

    #[Test]
    public function anApplicationPasswordWriteNeedsNoNonce(): void
    {
        // The credential authenticates: a read is granted.
        [$status] = $this->request('GET', self::NS . '/items/5', [$this->basic()]);
        self::assertSame(200, $status);

        // A wrong password authenticates nobody.
        [$status, $body] = $this->request('GET', self::NS . '/items/5', ['Authorization: Basic ' . base64_encode('admin:wrong')]);
        self::assertSame(401, $status);
        self::assertSame('unauthorized', $this->code($body));

        // The write is stateless: no nonce, the action runs.
        [$status, $body, $headers] = $this->write([$this->basic()]);
        self::assertSame(200, $status, $body);
        self::assertSame(['name' => 'x'], json_decode($body, true));
        self::assertSame([], $this->setCookies($headers), 'A stateless write sets no cookie.');

        // A browser header naming this site's own origin changes nothing.
        [$status, $body] = $this->write([$this->basic(), 'Origin: ' . $this->homeOrigin()]);
        self::assertSame(200, $status, $body);
        [$status, $body] = $this->write([$this->basic(), 'Sec-Fetch-Site: same-origin']);
        self::assertSame(200, $status, $body);
    }

    #[Test]
    public function aBearerTheProductConfirmsWritesWithNoNonce(): void
    {
        $bearer = 'Authorization: Bearer ' . self::$bearerToken;

        // The token plugin authenticates the token: a read is granted.
        [$status] = $this->request('GET', self::NS . '/items/5', [$bearer]);
        self::assertSame(200, $status);

        // A token the plugin does not know authenticates nobody.
        [$status, $body] = $this->request('GET', self::NS . '/items/5', ['Authorization: Bearer unknown']);
        self::assertSame(401, $status);
        self::assertSame('unauthorized', $this->code($body));

        // The product's bearerTokenCheck confirms it, so the write is
        // stateless: no nonce, the action runs, no cookie is set.
        [$status, $body, $headers] = $this->write([$bearer]);
        self::assertSame(200, $status, $body);
        self::assertSame(['name' => 'x'], json_decode($body, true));
        self::assertSame([], $this->setCookies($headers), 'A stateless write sets no cookie.');

        // A browser header naming another origin is still refused.
        [$status, $body] = $this->write([$bearer, 'Origin: https://evil.example']);
        self::assertSame(403, $status, $body);
        self::assertSame('csrf_token_mismatch', $this->code($body));

        // A token the plugin authenticates but the product's check does not
        // confirm is cookie-based: the write needs the nonce.
        [$status] = $this->request('GET', self::NS . '/items/5', [$bearer . RestFixtureKernel::UNCONFIRMED_SUFFIX]);
        self::assertSame(200, $status);
        [$status, $body] = $this->write([$bearer . RestFixtureKernel::UNCONFIRMED_SUFFIX]);
        self::assertSame(403, $status, $body);
        self::assertSame('csrf_token_mismatch', $this->code($body));

        // A login cookie keeps the request cookie-based: the token plugin
        // authenticates the user, but the write needs the nonce.
        $stale = 'Cookie: ' . LOGGED_IN_COOKIE . '=' . rawurlencode('admin|1|forged|forged');
        [$status, $body] = $this->write([$bearer, $stale]);
        self::assertSame(403, $status, $body);
        self::assertSame('csrf_token_mismatch', $this->code($body));
    }

    #[Test]
    public function aBrowserHeaderNamingAnotherOriginIsStillRefused(): void
    {
        foreach (['Origin: https://evil.example', 'Sec-Fetch-Site: cross-site', 'Referer: https://evil.example/page'] as $header) {
            [$status, $body] = $this->write([$this->basic(), $header]);
            self::assertSame(403, $status, $header);
            self::assertSame('csrf_token_mismatch', $this->code($body), $header);
        }
    }

    #[Test]
    public function aStatelessWriteStillNeedsTheCapability(): void
    {
        $basic = 'Authorization: Basic ' . base64_encode($this->plainLogin() . ':' . self::$plainPassword);

        [$status, $body] = $this->request('GET', self::NS . '/items/5', [$basic]);
        self::assertSame(403, $status);
        self::assertSame('forbidden', $this->code($body));

        [$status, $body] = $this->write([$basic]);
        self::assertSame(403, $status);
        self::assertSame('forbidden', $this->code($body));
    }

    #[Test]
    public function aLoginCookieWithoutANonceIsRefusedWhateverAuthorizationHeaderComesWithIt(): void
    {
        // A login cookie WordPress does not validate, with a valid application
        // password: WordPress authenticates the password, but the request
        // carries a login cookie, so it is cookie-based and needs the nonce.
        $stale = 'Cookie: ' . LOGGED_IN_COOKIE . '=' . rawurlencode('admin|1|forged|forged');
        [$status, $body] = $this->write([$this->basic(), $stale]);
        self::assertSame(403, $status, $body);
        self::assertSame('csrf_token_mismatch', $this->code($body));

        // A valid login cookie with the application password and no nonce:
        // WordPress authenticates by the cookie and, with no nonce, demotes
        // the request to the logged-out user (rest_cookie_check_errors()),
        // so the write never runs.
        $admin = get_user_by('login', 'admin');
        self::assertInstanceOf(WP_User::class, $admin);
        $valid = 'Cookie: ' . LOGGED_IN_COOKIE . '=' . rawurlencode(wp_generate_auth_cookie($admin->ID, time() + 3600, 'logged_in'));
        [$status, $body] = $this->write([$this->basic(), $valid]);
        self::assertSame(401, $status, $body);
        self::assertSame('unauthorized', $this->code($body));

        // A bearer header with the valid cookie is no different.
        [$status, $body] = $this->write(['Authorization: Bearer opaque', $valid]);
        self::assertSame(401, $status, $body);
        self::assertSame('unauthorized', $this->code($body));
    }

    #[Test]
    public function theProductSessionCookieDoesNotMakeAnApplicationPasswordWriteCookieBased(): void
    {
        // The product's own anonymous session cookie, correctly signed, as a
        // browser that visited the product before would send it.
        $cookie = new WpSessionCookie(WpSessionStorage::componentHash(RestFixtureKernel::COMPONENT));
        $id = $cookie->issue();
        $header = 'Cookie: ' . $cookie->name() . '=' . rawurlencode($cookie->value($id));

        // With the application password the write stays stateless: no nonce,
        // no session opened, no cookie set, no session record written.
        [$status, $body, $headers] = $this->write([$this->basic(), $header]);
        self::assertSame(200, $status, $body);
        self::assertSame([], $this->setCookies($headers));
        self::assertFalse(get_transient(WpSessionStorage::transientName(RestFixtureKernel::COMPONENT, $id)), 'No session record of the cookie was written.');

        // The session cookie alone is no credential.
        [$status, $body] = $this->write([$header]);
        self::assertSame(401, $status, $body);
        self::assertSame('unauthorized', $this->code($body));
    }

    /**
     * @param list<string> $headers
     *
     * @return array{0: int, 1: string, 2: list<string>}
     */
    private function write(array $headers): array
    {
        return $this->request('POST', self::NS . '/items', [...$headers, 'Content-Type: application/json'], '{"name":"x"}');
    }

    private function basic(): string
    {
        return 'Authorization: Basic ' . base64_encode('admin:' . self::$password);
    }

    private function plainLogin(): string
    {
        $user = get_user_by('id', self::$plainUser);
        self::assertInstanceOf(WP_User::class, $user);

        return $user->user_login;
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
     * @return list<string>
     */
    private function setCookies(array $headers): array
    {
        return array_values(array_filter($headers, static fn (string $line): bool => stripos($line, 'Set-Cookie:') === 0));
    }

    /**
     * @param list<string> $headers
     *
     * @return array{0: int, 1: string, 2: list<string>}
     */
    private function request(string $method, string $route, array $headers, string $content = ''): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", ['Host: localhost', ...$headers]),
            'content' => $content,
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 20,
        ]]);
        $body = file_get_contents('http://127.0.0.1:' . self::$port . '/?rest_route=' . rawurlencode($route), false, $context);
        $lines = \function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : $http_response_header;
        self::assertNotSame([], $lines, 'No response from the php -S server.');

        return [(int) (explode(' ', $lines[0])[1] ?? 0), \is_string($body) ? $body : '', array_values($lines)];
    }
}
