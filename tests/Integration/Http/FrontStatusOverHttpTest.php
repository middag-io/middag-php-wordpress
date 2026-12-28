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

use Middag\WordPress\Tests\Integration\Http\Fixture\FrontFixtureKernel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WP_User;

/**
 * WP-008, the status contract of the front entry, over real HTTP with the
 * production emitter. WordPress has sent a status line before
 * `template_redirect` (`WP::handle_404()` calls `status_header()`), and PHP
 * keeps a status line sent with `header()` against `http_response_code()`,
 * so the emitter must send a status line of its own: a refusal is 401, 403,
 * 405 or 500 on the wire, a login redirect is a 303, and a query WordPress
 * reads as a missing page (`?paged=50`) never changes the status of a route.
 *
 * @internal
 */
final class FrontStatusOverHttpTest extends TestCase
{
    /** @var null|resource */
    private static $server;

    private static int $port = 0;

    private static mixed $permalinks = '';

    /** @var array{viewer: int, stranger: int} */
    private static array $users = ['viewer' => 0, 'stranger' => 0];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$permalinks = get_option('permalink_structure');
        update_option('permalink_structure', '/%postname%/');
        delete_option(FrontFixtureKernel::COMPONENT . '_rewrite_fingerprint');

        foreach (['viewer' => true, 'stranger' => false] as $name => $granted) {
            $id = wp_insert_user([
                'user_login' => 'front_http_' . $name,
                'user_pass' => wp_generate_password(),
                'user_email' => $name . '@front-http.example.org',
                'role' => 'subscriber',
            ]);
            self::assertIsInt($id);
            self::$users[$name] = $id;

            if ($granted) {
                $user = get_user_by('id', $id);
                self::assertInstanceOf(WP_User::class, $user);
                $user->add_cap(FrontFixtureKernel::CAPABILITIES['orders.view']);
            }
        }

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        self::$port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/Fixture/front-server.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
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

        require_once ABSPATH . 'wp-admin/includes/user.php';

        foreach (self::$users as $id) {
            if ($id > 0) {
                wp_delete_user($id);
            }
        }

        update_option('permalink_structure', self::$permalinks);
        delete_option(FrontFixtureKernel::COMPONENT . '_rewrite_fingerprint');
        $GLOBALS['wp_rewrite']->init();
        flush_rewrite_rules(false);

        parent::tearDownAfterClass();
    }

    #[Test]
    public function aGrantedRouteIs200WhateverWordPressSentBefore(): void
    {
        // Warm the rewrite rules: the first request of the plugin stores them.
        $this->request('GET', '/front-it/welcome');

        [$status, , $body] = $this->request('GET', '/front-it/welcome');
        self::assertSame(200, $status);
        self::assertSame('welcome', $body);

        [$status, , $body] = $this->request('GET', '/front-it/welcome?paged=50');
        self::assertSame(200, $status);
        self::assertSame('welcome', $body);

        [$status, , $body] = $this->request('GET', '/front-it/orders/42?paged=50', $this->as('viewer'));
        self::assertSame(200, $status);
        self::assertSame('order 42', $body);
    }

    #[Test]
    public function anInertiaPageCarriesTheUrlTheBrowserIsOnWithItsQuery(): void
    {
        // The client puts the page's url in the address bar and requests it
        // again on the next visit, so it is the browser's URL, query included,
        // not the route path the kernel matched (WP-007).
        $this->request('GET', '/front-it/welcome');

        [$status, , $body] = $this->request('GET', '/front-it/wizard?step=2', ['X-Inertia: true', 'X-Requested-With: XMLHttpRequest']);

        self::assertSame(200, $status, $body);
        $page = json_decode($body, true);
        self::assertIsArray($page, $body);
        self::assertSame('Wizard/Step', $page['component'] ?? null);
        self::assertSame('/front-it/wizard?step=2', $page['url'] ?? null);
    }

    #[Test]
    public function aTablesNamespacedQueryReachesTheRouteAndStaysInTheInertiaUrl(): void
    {
        // The table's query sits under its own key beside WordPress's `paged`:
        // the route reads it, and the page's url is the browser's, nested query included.
        $this->request('GET', '/front-it/welcome');
        $uri = '/front-it/wizard?paged=3&tickets%5Bpage%5D=2&tickets%5Bsort%5D=title';

        [$status, , $body] = $this->request('GET', $uri, ['X-Inertia: true', 'X-Requested-With: XMLHttpRequest']);

        self::assertSame(200, $status, $body);
        $page = json_decode($body, true);
        self::assertIsArray($page, $body);
        self::assertSame($uri, $page['url'] ?? null);
        self::assertSame(['page' => '2', 'sort' => 'title'], $page['props']['tickets'] ?? null);
    }

    #[Test]
    public function aPublicRouteAfterHandle404AnswersItsOwnStatus(): void
    {
        $this->request('GET', '/front-it/welcome');

        // `?paged=50` makes WP::handle_404() send a 404 status line with
        // header() before template_redirect; http_response_code() alone
        // would not change it.
        [$status, $headers, $body] = $this->request('GET', '/front-it/welcome?paged=50');

        self::assertSame('404', $headers['x-front-it-status-before'] ?? null, 'WordPress sent its 404 first');
        self::assertSame(200, $status);
        self::assertSame('welcome', $body);
    }

    #[Test]
    public function aRefusalCarriesItsOwnStatusOnTheWire(): void
    {
        $this->request('GET', '/front-it/welcome');

        [$status] = $this->request('GET', '/front-it/orders/42', ['Accept: application/json']);
        self::assertSame(401, $status);

        [$status, , $body] = $this->request('GET', '/front-it/orders/42', $this->as('stranger'));
        self::assertSame(403, $status);
        self::assertStringNotContainsString('order 42', $body);

        [$status, $headers] = $this->request('POST', '/front-it/orders/42', $this->as('viewer'));
        self::assertSame(405, $status);
        self::assertSame('GET', $headers['allow'] ?? null);

        [$status, , $body] = $this->request('GET', '/front-it/orders/42', [...$this->as('viewer'), 'X-Front-It-Host-Error: 1']);
        self::assertSame(500, $status);
        self::assertStringNotContainsString('order 42', $body);
    }

    #[Test]
    public function anAnonymousPageRequestIsRedirectedToTheLogin(): void
    {
        $this->request('GET', '/front-it/welcome');

        // The framework's access listener answers a browser with a 303.
        [$status, $headers] = $this->request('GET', '/front-it/orders/42', ['Accept: text/html']);
        self::assertSame(303, $status);
        self::assertStringContainsString('wp-login.php', $headers['location'] ?? '');

        [, $headers] = $this->request('GET', '/front-it/orders/42?tab=items', ['Accept: text/html']);
        parse_str((string) parse_url($headers['location'] ?? '', PHP_URL_QUERY), $query);
        self::assertSame('/front-it/orders/42?tab=items', $query['redirect_to'] ?? null, 'the login brings the user back to the page');
    }

    /**
     * The login cookie of a user, as a request header.
     *
     * @param 'stranger'|'viewer' $user
     *
     * @return list<string>
     */
    private function as(string $user): array
    {
        $cookie = wp_generate_auth_cookie(self::$users[$user], time() + 3600, 'logged_in');

        // The server's site address is the suite's server, so is the hash
        // in the cookie name (`COOKIEHASH`, wp-includes/default-constants.php).
        $name = 'wordpress_logged_in_' . md5('http://127.0.0.1:' . self::$port);

        return ['Cookie: ' . $name . '=' . rawurlencode($cookie)];
    }

    /**
     * @param list<string> $headers
     *
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function request(string $method, string $uri, array $headers = []): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", ['Host: 127.0.0.1:' . self::$port, ...$headers]),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 20,
        ]]);
        $body = file_get_contents('http://127.0.0.1:' . self::$port . $uri, false, $context);
        $lines = \function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : $http_response_header;
        self::assertNotSame([], $lines, 'No response from the php -S server.');
        $parsed = [];

        foreach (\array_slice($lines, 1) as $line) {
            [$name, $value] = array_map(trim(...), explode(':', $line, 2) + [1 => '']);
            $parsed[strtolower($name)] = $value;
        }

        return [(int) (explode(' ', $lines[0])[1] ?? 0), $parsed, \is_string($body) ? $body : ''];
    }
}
