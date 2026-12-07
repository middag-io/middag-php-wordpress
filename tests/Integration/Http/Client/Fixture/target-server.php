<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The router of a `php -S` target of the HTTP client tests. It records every
// request it receives (the tag of the listening address, the request target,
// which is absolute when the request came as to a proxy, and the Host
// header) in the file MIDDAG_HIT_LOG names, then answers by path:
// `/redirect?to=<url>&status=<3xx>` redirects, `/status/<code>` answers that
// code, anything else answers 200 with the tag.

$log = (string) getenv('MIDDAG_HIT_LOG');
$tag = (string) getenv('MIDDAG_HIT_TAG');
$target = (string) ($_SERVER['REQUEST_URI'] ?? '/');

file_put_contents($log, json_encode([
    'tag' => $tag,
    'target' => $target,
    'host' => (string) ($_SERVER['HTTP_HOST'] ?? ''),
    'authorization' => isset($_SERVER['HTTP_AUTHORIZATION']),
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);

$path = (string) parse_url($target, PHP_URL_PATH);
parse_str((string) parse_url($target, PHP_URL_QUERY), $query);

if ($path === '/redirect' && is_string($query['to'] ?? null)) {
    header('Location: ' . $query['to'], true, (int) ($query['status'] ?? 302));

    return true;
}

if (preg_match('#^/status/(\d{3})$#', $path, $match) === 1) {
    http_response_code((int) $match[1]);
    echo 'status ' . $match[1];

    return true;
}

echo 'ok ' . $tag;

return true;
