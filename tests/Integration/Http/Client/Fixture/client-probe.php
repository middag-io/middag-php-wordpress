<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// Sends one request through the WordPress HTTP client of a real WordPress,
// in a process of its own, so a test can define the constants WordPress
// reads once (WP_HTTP_BLOCK_EXTERNAL, WP_ACCESSIBLE_HOSTS, WP_PROXY_*)
// before WordPress loads. The first argument is a JSON object:
// - constants: name => value, defined before WordPress loads;
// - home: the `home` option of this request (WordPress skips its own address
//   check for that host);
// - siteurl: the `siteurl` option (WP_HTTP_BLOCK_EXTERNAL, on in the suite's
//   wp-config.php, lets requests to that host through, and the proxy is
//   never used for it);
// - keepSiteHost: keep WordPress core's allowance of the site's host
//   (allowed_http_request_hosts), off by default;
// - allow: hosts the `http_request_host_is_external` filter allows;
// - ports: ports `http_allowed_safe_ports` adds;
// - filters: hook => value, a filter that returns the value;
// - dns: host => list of answers for the guard's DNS seam, one per call, the
//   last repeated; null for the system resolver;
// - method, url, options: the request;
// - withOptions: give the options to withOptions() instead of the request;
// - dumpOptions: print WpHttpOptions::toArray() instead of sending.
// It prints a JSON object: ok, status, body or class, transport, message, and
// the number of DNS answers the seam gave per host.

use Middag\WordPress\Http\Client\WpDestinationGuard;
use Middag\WordPress\Http\Client\WpHttpClientFactory;
use Middag\WordPress\Http\Client\WpHttpOptions;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

/** @var array<string, mixed> $config */
$config = json_decode((string) ($argv[1] ?? '{}'), true, 512, JSON_THROW_ON_ERROR);

foreach ((array) ($config['constants'] ?? []) as $name => $value) {
    define((string) $name, $value);
}

require dirname(__DIR__, 5) . '/vendor/autoload.php';

$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';

define('WP_USE_THEMES', false);

require rtrim((string) getenv('WORDPRESS_DIR'), '/') . '/wp-load.php';

if (is_string($config['home'] ?? null)) {
    $home = $config['home'];
    add_filter('pre_option_home', static fn (): string => $home);
}

if (is_string($config['siteurl'] ?? null)) {
    $siteurl = $config['siteurl'];
    add_filter('pre_option_siteurl', static fn (): string => $siteurl);
}

// WordPress core allows the site's own host through
// http_request_host_is_external; the probe takes that off unless asked.
if (($config['keepSiteHost'] ?? false) !== true) {
    remove_filter('http_request_host_is_external', 'allowed_http_request_hosts', 10);
}

$allow = (array) ($config['allow'] ?? []);
add_filter('http_request_host_is_external', static fn (mixed $external, string $host): mixed => in_array($host, $allow, true) ? true : $external, 10, 2);

$ports = array_map('intval', (array) ($config['ports'] ?? []));
add_filter('http_allowed_safe_ports', static fn (array $allowed): array => [...$allowed, ...$ports]);

foreach ((array) ($config['filters'] ?? []) as $hook => $value) {
    add_filter((string) $hook, static fn (): mixed => $value, 99);
}

$calls = [];
$dns = $config['dns'] ?? null;
$resolve = null;

if (is_array($dns)) {
    $resolve = static function (string $host) use ($dns, &$calls): array {
        $answers = array_values((array) ($dns[$host] ?? []));
        $index = $calls[$host] = ($calls[$host] ?? 0) + 1;

        if ($answers === []) {
            return [];
        }

        return [(string) $answers[min($index, count($answers)) - 1]];
    };
}

if (($config['dumpOptions'] ?? false) === true) {
    echo json_encode(['options' => (new WpHttpOptions())->toArray()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

    exit(0);
}

$client = WpHttpClientFactory::build(new WpHttpOptions((float) ($config['timeout'] ?? 3.0)), new WpDestinationGuard($resolve));

try {
    $options = (array) ($config['options'] ?? []);

    if (($config['withOptions'] ?? false) === true) {
        $client = $client->withOptions($options);
        $options = [];
    }

    $response = $client->request((string) ($config['method'] ?? 'GET'), (string) $config['url'], $options);
    $status = $response->getStatusCode();
    $result = ['ok' => true, 'status' => $status, 'body' => $response->getContent(false), 'primary_ip' => $response->getInfo('primary_ip')];
} catch (Throwable $throwable) {
    $result = ['ok' => false, 'class' => $throwable::class, 'transport' => $throwable instanceof TransportExceptionInterface, 'message' => $throwable->getMessage()];
}

echo json_encode($result + ['calls' => $calls], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
