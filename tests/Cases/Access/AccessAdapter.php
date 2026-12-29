<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Access;

use LogicException;
use Middag\Framework\Tests\Cases\Access\WebServer;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Symfony\Component\HttpFoundation\Response;
use WP_Session_Tokens;

/**
 * Does what the browser and the other systems do, over HTTP: it keeps the
 * cookies and sends the headers. The site runs in the web server of PHP, in
 * production, behind a server that ends the https. Who signs in uses the page of
 * WordPress, because the session is of the host.
 *
 * The same routes are of the REST API and, by the front entry, pages of the site.
 */
final class AccessAdapter
{
    /** What a browser that has Sec-Fetch-Site sends. */
    public const string NEW_BROWSER = '';

    /** What a browser that does not have it sends: only the origin. */
    public const string OLD_BROWSER = 'only with the origin';

    private const string ORIGIN = 'https://app.example.org';

    /** @var array<string, int> */
    private array $people = [];

    /** @var array<string, array<string, list<string>>> what our screen gave to each session, which it opened once */
    private array $numbers = [];

    private readonly WebServer $server;

    /** @var array<string, mixed> */
    private array $world;

    /** @var array<string, array<string, string>> the cookies of each session */
    private array $browsers = [];

    /** @param array<string, mixed> $suite */
    public function __construct(array $suite, private readonly TemporaryProject $project, private readonly string $browser, private readonly bool $byRest)
    {
        $world = $suite['world'];
        $this->world = [
            'at' => 0,
            'down' => false,
            'permissions' => array_map(static fn (array $customers): array => array_merge(...array_values($customers)), $world['permissions']),
            'customers' => array_map(static fn (array $customers): string => (string) array_key_first($customers), $world['permissions']),
            'contracts' => $world['contracts'],
            'credentials' => $world['credentials'],
        ];
        $this->tell([]);
        update_option('home', self::ORIGIN);
        update_option('siteurl', self::ORIGIN);

        foreach (array_keys($world['permissions']) as $person) {
            $id = username_exists($person) ?: wp_insert_user(['user_login' => $person, 'user_pass' => 'secret', 'user_email' => "{$person}@example.org", 'role' => 'subscriber']);
            $this->people[$person] = $id;
            $this->world['customers'][$id] = $this->world['customers'][$person];
            WP_Session_Tokens::get_instance($id)->destroy_all();
        }

        $this->tell([]);
        $this->server = new WebServer(__DIR__ . '/../Host/web.php', $project->directory, ['CASE_FOLDER' => $project->directory, 'CASE_SITE' => __DIR__ . '/site.php']);
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function sign_in(array $step): array
    {
        $this->tell(['at' => $step['at']]);
        $cookies = isset($step['carrying']) ? $this->cookiesOf($step['carrying']) : [];
        $answer = $this->send('POST', '/wp-login.php', $cookies, $this->whereFrom('app') + ['Content-Type' => 'application/x-www-form-urlencoded'], http_build_query(['log' => $step['sub'], 'pwd' => 'secret']));
        $this->browsers[$step['as']] = $cookies = $this->keep($cookies, $answer);
        $this->numbers[(string) json_encode($cookies)] = $this->open($cookies);

        return ['entered' => $answer['status'] === Response::HTTP_FOUND && preg_grep('/^wordpress_logged_in_/', array_keys($cookies)) !== []];
    }

    /**
     * Somebody else has a copy of the cookie, so the one of before is kept.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function sign_out(array $step): array
    {
        $this->tell(['at' => $step['at']]);
        $cookies = $this->cookiesOf($step['session']);
        $answer = $this->send('GET', '/wp-login.php?action=logout&_wpnonce=' . $this->open($cookies)['x-leave'][0], $cookies);

        if ($answer['status'] !== Response::HTTP_FOUND) {
            throw new LogicException("Leaving answered {$answer['status']}: {$answer['body']}");
        }

        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function end_sessions(array $step): array
    {
        $this->tell(['at' => $step['at']]);
        $answer = $this->send('POST', $this->address('POST', '/end-sessions') . "?sub={$this->people[$step['sub']]}", []);

        if ($answer['status'] !== Response::HTTP_NO_CONTENT) {
            throw new LogicException("Ending the sessions answered {$answer['status']}: {$answer['body']}");
        }

        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function set(array $step): array
    {
        $this->tell(['at' => $step['at']] + ($step['permissions'] === 'down'
            ? ['down' => true]
            : ['permissions' => [$step['sub'] => $step['permissions']] + $this->world['permissions']]));

        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function request(array $step): array
    {
        $this->tell(['at' => $step['at']]);
        $cookies = isset($step['session']) ? $this->cookiesOf($step['session']) : [];
        $from = $step['from'] ?? 'nothing';
        $target = $this->address($step['method'], $step['path']);
        $headers = $this->whereFrom($from);

        // A page of ours sends its number. So does it in a read by REST, where
        // WordPress knows nobody without it. A read that the case says nothing of is one of these.
        if ($from === 'app' || ($this->byRest && $from === 'nothing' && $step['method'] === 'GET' && $cookies !== [])) {
            $headers['X-WP-Nonce'] = ($this->numbers[(string) json_encode($cookies)] ??= $this->open($cookies))[$this->byRest ? 'x-rest' : 'x-page'][0];
        }

        if (isset($step['credential'])) {
            $headers['Authorization'] = "Bearer {$step['credential']}";
        }

        if (isset($step['method_override'])) {
            $headers['X-HTTP-Method-Override'] = $step['method_override'];
            $target .= "?_method={$step['method_override']}";
        }

        @unlink($this->project->directory . '/ran');
        $answer = $this->send($step['method'], $target, $cookies, $headers, isset($step['body']) ? json_encode((object) $step['body'], JSON_THROW_ON_ERROR) : '');
        $body = json_decode($answer['body'], true);
        $kept = implode(', ', $answer['headers']['cache-control'] ?? []);

        return [
            'status' => $answer['status'],
            'ran' => is_file($this->project->directory . '/ran'),
            'code' => $body['error'] ?? $body['code'] ?? null,
            'cacheable' => !str_contains($kept, 'private') && !str_contains($kept, 'no-store'),
        ];
    }

    /** @return array<string, list<string>> the headers that our own screen receives, with no cookie sent */
    public function stop(): void
    {
        $this->server->stop();
    }

    /** @return array<string, string> a name that is not of a session is a value that somebody chose */
    private function cookiesOf(string $session): array
    {
        return $this->browsers[$session] ?? ['wordpress_logged_in_' . md5(self::ORIGIN) => $session, 'wordpress_sec_' . md5(self::ORIGIN) => $session];
    }

    /**
     * Opens our screen, which gives the token to who has a session.
     *
     * @param array<string, string> $cookies
     *
     * @return array<string, string>
     */
    private function open(array $cookies): array
    {
        return $this->send('GET', '/our-screen', $cookies)['headers'];
    }

    /**
     * @param array<string, string> $cookies
     */
    private function address(string $method, string $path): string
    {
        return ($this->byRest ? '/wp-json/proof/v1' : '/proof-page/' . strtolower($method)) . $path;
    }

    /** @return array<string, string> */
    private function whereFrom(string $from): array
    {
        [$origin, $site] = match ($from) {
            'app' => [self::ORIGIN, 'same-origin'],
            'other_site' => ['https://other.example', 'cross-site'],
            'sibling' => ['https://blog.example.org', 'same-site'],
            'lookalike' => [self::ORIGIN . '.other.example', 'cross-site'],
            'null_origin' => ['null', 'cross-site'],
            'nothing' => [null, null],
        };

        return ($origin === null ? [] : ['Origin' => $origin])
            + ($site === null || $this->browser === self::OLD_BROWSER ? [] : ['Sec-Fetch-Site' => $site]);
    }

    /**
     * @param array<string, string>                                                  $cookies
     * @param array{status: int, headers: array<string, list<string>>, body: string} $answer
     *
     * @return array<string, string>
     */
    private function keep(array $cookies, array $answer): array
    {
        foreach ($answer['headers']['set-cookie'] ?? [] as $line) {
            [$name, $value] = explode('=', explode(';', $line, 2)[0], 2);
            $cookies[$name] = rawurldecode($value);
        }

        return $cookies;
    }

    /**
     * @param array<string, string> $cookies
     * @param array<string, string> $headers
     *
     * @return array{status: int, headers: array<string, list<string>>, body: string}
     */
    private function send(string $method, string $target, array $cookies, array $headers = [], string $body = ''): array
    {
        return $this->server->request($method, $target, $headers + [
            'Host' => 'app.example.org',
            'X-Forwarded-For' => '192.0.2.1',
            'X-Forwarded-Host' => 'app.example.org',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Port' => '443',
            'Accept' => 'application/json',
        ] + ($body === '' || isset($headers['Content-Type']) ? [] : ['Content-Type' => 'application/json'])
          + ($cookies === [] ? [] : ['Cookie' => implode('; ', array_map(static fn (string $name, string $value): string => $name . '=' . rawurlencode($value), array_keys($cookies), $cookies))]), $body);
    }

    /** @param array<string, mixed> $change */
    private function tell(array $change): void
    {
        $this->world = $change + $this->world;
        file_put_contents($this->project->directory . '/world.json', json_encode($this->world, JSON_THROW_ON_ERROR));
    }
}
