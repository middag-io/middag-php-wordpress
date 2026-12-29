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

use Middag\WordPress\Http\Session\WpSessionCookie;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Tests\Integration\Http\Fixture\RestFixtureKernel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WP_Application_Passwords;
use WP_Session_Tokens;
use WP_User;

/**
 * WP-004 rule 7 and WP-008 rule 14, over real HTTP: a write authenticated by
 * an application password, or by a bearer token that the plugin's
 * `bearerTokenCheck` confirms, with no login cookie and no `X-WP-Nonce`, is
 * stateless and needs no nonce, because the host session storage of WP-013
 * reports no session for it and the CSRF check asks the verifier's stateless
 * hook. The exemption is narrow: the capability still applies, a browser
 * header naming another origin is still refused, a login cookie keeps the
 * request cookie-based whatever `Authorization` header comes with it, and
 * the plugin's own session cookie neither opens a session nor makes the
 * request cookie-based.
 *
 * @internal
 */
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

        // A user with no capability of the plugin, with a password of their own.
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
    public function aBearerThePluginConfirmsWritesWithNoNonce(): void
    {
        $bearer = 'Authorization: Bearer ' . self::$bearerToken;

        // The token plugin authenticates the token: a read is granted.
        [$status] = $this->request('GET', self::NS . '/items/5', [$bearer]);
        self::assertSame(200, $status);

        // A token the plugin does not know authenticates nobody.
        [$status, $body] = $this->request('GET', self::NS . '/items/5', ['Authorization: Bearer unknown']);
        self::assertSame(401, $status);
        self::assertSame('unauthorized', $this->code($body));

        // The plugin's bearerTokenCheck confirms it, so the write is
        // stateless: no nonce, the action runs, no cookie is set.
        [$status, $body, $headers] = $this->write([$bearer]);
        self::assertSame(200, $status, $body);
        self::assertSame(['name' => 'x'], json_decode($body, true));
        self::assertSame([], $this->setCookies($headers), 'A stateless write sets no cookie.');

        // A browser never attaches a bearer token by itself, so the write is
        // accepted from another origin too: the origin check guards ambient
        // credentials, a cookie or HTTP Basic, only.
        [$status, $body] = $this->write([$bearer, 'Origin: https://elsewhere.example']);
        self::assertSame(200, $status, $body);

        // A token the plugin authenticates but the plugin's check does not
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
    public function anyLoginCookieOverHttpOrHttpsMakesAnApplicationPasswordWriteNeedTheNonce(): void
    {
        // Each login cookie of WordPress, whatever its value: its presence
        // alone makes the request cookie-based, so an application password
        // that comes with it does not exempt the write from the nonce.
        foreach (['http' => [], 'https' => ['X-Rest-Fixture-Https: 1']] as $scheme => $https) {
            foreach (['LOGGED_IN_COOKIE' => LOGGED_IN_COOKIE, 'AUTH_COOKIE' => AUTH_COOKIE, 'SECURE_AUTH_COOKIE' => SECURE_AUTH_COOKIE] as $constant => $name) {
                $cookie = 'Cookie: ' . $name . '=' . rawurlencode('admin|1|forged|forged');
                [$status, $body] = $this->write([$this->basic(), $cookie, ...$https]);
                self::assertSame(403, $status, $scheme . ' ' . $constant . ': ' . $body);
                self::assertSame('csrf_token_mismatch', $this->code($body), $scheme . ' ' . $constant);
            }

            // Without a login cookie the same write is stateless on both schemes.
            [$status, $body] = $this->write([$this->basic(), ...$https]);
            self::assertSame(200, $status, $scheme . ': ' . $body);
        }
    }

    #[Test]
    public function aSafeMethodWordPressOverridesIntoAWriteNeedsTheNonce(): void
    {
        // A link of another site makes the browser send a GET with no Origin,
        // no Referer (`<meta name=referrer content=no-referrer>`) and the Basic
        // credentials it keeps for the site; WordPress turns the method into
        // the one `?_method=` or `X-HTTP-Method-Override` names.
        foreach ([['/items/7', '&_method=DELETE', []], ['/items/7', '&_method=delete', []], ['/items/7', '', ['X-HTTP-Method-Override: DELETE']], ['/items', '&_method=POST', []]] as [$path, $query, $headers]) {
            $label = $path . $query . implode(' ', $headers);
            [$status, $body] = $this->request('GET', self::NS . $path, [$this->basic(), ...$headers], '', $query);
            self::assertSame(403, $status, $label . ': ' . $body);
            self::assertSame('csrf_token_mismatch', $this->code($body), $label);
        }

        // HEAD is a safe method too.
        [$status] = $this->request('HEAD', self::NS . '/items/7', [$this->basic()], '', '&_method=DELETE');
        self::assertSame(403, $status);

        // The client of an API sends the real method, and stays stateless.
        [$status, $body] = $this->request('DELETE', self::NS . '/items/7', [$this->basic()]);
        self::assertSame(200, $status, $body);
        [$status, $body] = $this->write([$this->basic()]);
        self::assertSame(200, $status, $body);
        [$status, $body, $headers] = $this->request('GET', self::NS . '/items/5', [$this->basic()]);
        self::assertSame(200, $status, $body);
        self::assertSame([], $this->setCookies($headers));
    }

    #[Test]
    public function aWriteThatNamesAReadIsStillAWrite(): void
    {
        // A form of another site sends a POST; WordPress routes it as the GET
        // that `?_method=` or the header names, to an address that is public.
        foreach ([['&_method=GET', []], ['&_method=get', []], ['', ['X-HTTP-Method-Override: GET']]] as [$query, $headers]) {
            [$status, $body] = $this->request('POST', self::NS . '/ping', ['Origin: https://other.example', 'Content-Type: application/x-www-form-urlencoded', ...$headers], 'a=1', $query);
            self::assertSame(403, $status, $query . ': ' . $body);
            self::assertSame('csrf_token_mismatch', $this->code($body));
        }

        // A read from a link of another site, and the client of an API, go on.
        [$status, $body] = $this->request('GET', self::NS . '/ping', ['Origin: https://other.example']);
        self::assertSame(200, $status, $body);
        [$status, $body] = $this->request('POST', self::NS . '/items/5', [$this->basic()], '', '&_method=GET');
        self::assertSame(200, $status, $body);
    }

    #[Test]
    public function anApplicationPasswordCountsOnlyWhenWordPressValidatedIt(): void
    {
        // A Basic header WordPress does not validate authenticates nobody: the
        // header present is no credential, and the write never runs.
        foreach (['admin:wrong', 'admin:' . self::$password . 'x', 'nobody:' . self::$password] as $credentials) {
            [$status, $body] = $this->write(['Authorization: Basic ' . base64_encode($credentials)]);
            self::assertSame(401, $status, $credentials . ': ' . $body);
            self::assertSame('unauthorized', $this->code($body), $credentials);
        }

        // With application passwords turned off WordPress validates none.
        [$status, $body] = $this->write([$this->basic(), 'X-Rest-Fixture-No-App-Passwords: 1']);
        self::assertSame(401, $status, $body);
        self::assertSame('unauthorized', $this->code($body));

        // A plugin that signs the user in from the server's Basic credentials,
        // which a browser sends again on every request to the site: the user
        // is logged in and a Basic header is present, but WordPress validated
        // no application password, so the write is cookie-like and needs the
        // nonce. A read is granted on the capability.
        $ambient = ['Authorization: Basic ' . base64_encode('admin:server-password'), 'X-Rest-Fixture-No-App-Passwords: 1', 'X-Rest-Fixture-Ambient: 1'];
        [$status, $body] = $this->request('GET', self::NS . '/items/5', $ambient);
        self::assertSame(200, $status, $body);
        [$status, $body] = $this->write($ambient);
        self::assertSame(403, $status, $body);
        self::assertSame('csrf_token_mismatch', $this->code($body));
    }

    #[Test]
    public function aConfirmedBearerFromAnotherOriginIsStatelessOnlyAsTheUserItsTokenSet(): void
    {
        $evil = 'Origin: https://evil.example';
        $attackerToken = 'Authorization: Bearer ' . self::$bearerToken . RestFixtureKernel::AS_USER_SUFFIX . $this->plainLogin();
        $victimSso = 'Cookie: ' . RestFixtureKernel::SSO_COOKIE . '=admin';

        // The attack: a page of another origin sends the attacker's own
        // confirmed token and, with credentials: 'include', the victim's SSO
        // cookie, which is no WordPress login cookie. The SSO plugin signs in
        // the victim after the token plugin, so the token did not set the
        // current user: the write needs the nonce.
        [$status, $body] = $this->write([$attackerToken, $victimSso, $evil]);
        self::assertSame(403, $status, $body);
        self::assertSame('csrf_token_mismatch', $this->code($body));

        // The same token with a valid WordPress login cookie of the victim:
        // the login cookie keeps the request cookie-based, and with no nonce
        // WordPress demotes it to the logged-out user, so the write never runs.
        $admin = get_user_by('login', 'admin');
        self::assertInstanceOf(WP_User::class, $admin);
        $victimLogin = 'Cookie: ' . LOGGED_IN_COOKIE . '=' . rawurlencode(wp_generate_auth_cookie($admin->ID, time() + 3600, 'logged_in'));
        [$status, $body] = $this->write([$attackerToken, $victimLogin, $evil]);
        self::assertSame(401, $status, $body);
        self::assertSame('unauthorized', $this->code($body));

        // The token of the current user: the SSO cookie names the same user
        // the token set, so the write is stateless from another origin too.
        [$status, $body] = $this->write(['Authorization: Bearer ' . self::$bearerToken, $victimSso, $evil]);
        self::assertSame(200, $status, $body);
    }

    #[Test]
    public function aConfirmedBearerIsNeverStatelessWithoutTheCheckOfThePlugin(): void
    {
        $bearer = 'Authorization: Bearer ' . self::$bearerToken;
        $noCheck = 'X-Rest-Fixture-No-Bearer-Check: 1';

        // The token plugin authenticates the request: a read is granted.
        [$status, $body] = $this->request('GET', self::NS . '/items/5', [$bearer, $noCheck]);
        self::assertSame(200, $status, $body);

        // With no check registered the write needs the nonce.
        [$status, $body] = $this->write([$bearer, $noCheck]);
        self::assertSame(403, $status, $body);
        self::assertSame('csrf_token_mismatch', $this->code($body));

        // The same token with the check of the plugin is stateless.
        [$status, $body] = $this->write([$bearer]);
        self::assertSame(200, $status, $body);
    }

    #[Test]
    public function anInternalRequestInsideACookieRequestDoesNotBecomeStateless(): void
    {
        $admin = get_user_by('login', 'admin');
        self::assertInstanceOf(WP_User::class, $admin);
        $expiration = time() + 3600;
        $token = WP_Session_Tokens::get_instance($admin->ID)->create($expiration);
        $cookie = wp_generate_auth_cookie($admin->ID, $expiration, 'logged_in', $token);

        // The REST nonce of that login session, as the page that holds it has it.
        $previous = $_COOKIE[LOGGED_IN_COOKIE] ?? null;
        $_COOKIE[LOGGED_IN_COOKIE] = $cookie;
        wp_set_current_user($admin->ID);

        try {
            $nonce = wp_create_nonce('wp_rest');
        } finally {
            wp_set_current_user(0);

            if ($previous === null) {
                unset($_COOKIE[LOGGED_IN_COOKIE]);
            } else {
                $_COOKIE[LOGGED_IN_COOKIE] = $previous;
            }
        }

        // The outer request is the user's, by cookie and nonce; the write it
        // runs through rest_do_request() carries no nonce and is refused.
        [$status, $body] = $this->request('GET', self::NS . '/ping', ['Cookie: ' . LOGGED_IN_COOKIE . '=' . rawurlencode($cookie), 'X-WP-Nonce: ' . $nonce, 'X-Rest-Fixture-Inner-Write: 1']);
        self::assertSame(200, $status, $body);
        self::assertSame(['inner_status' => 403, 'inner_code' => 'csrf_token_mismatch'], json_decode($body, true));

        // The verdict is the physical request's: inside a request WordPress
        // authenticated by an application password, the internal write is
        // stateless like the request that runs it.
        [$status, $body] = $this->request('GET', self::NS . '/ping', [$this->basic(), 'X-Rest-Fixture-Inner-Write: 1']);
        self::assertSame(200, $status, $body);
        self::assertSame(['inner_status' => 200, 'inner_code' => null], json_decode($body, true));
    }

    #[Test]
    public function thePluginSessionCookieDoesNotMakeAnApplicationPasswordWriteCookieBased(): void
    {
        // The plugin's own anonymous session cookie, correctly signed, as a
        // browser that visited the plugin before would send it.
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

        return \is_array($data) ? ($data['code'] ?? $data['error'] ?? null) : null;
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

        return [(int) (explode(' ', $lines[0])[1] ?? 0), \is_string($body) ? $body : '', array_values($lines)];
    }
}
