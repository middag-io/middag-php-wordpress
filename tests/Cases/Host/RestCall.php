<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Host;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use WP_REST_Server;

/**
 * One request to the REST API of this WordPress, in this process: the server of
 * WordPress serves it, and only the headers go to a list and not to PHP.
 */
class RestCall extends WP_REST_Server
{
    private int $status = 200;

    /** @var array<string, list<string>> */
    private array $sent = [];

    public function send_header($key, $value): void
    {
        $this->sent[$key] = [$value];
    }

    public function remove_header($key): void
    {
        unset($this->sent[$key]);
    }

    public static function send(Request $request, string $below): Response
    {
        if (!defined('REST_REQUEST')) {
            define('REST_REQUEST', true);
        }
        $path = $below . $request->getPathInfo();
        $before = [$_GET, $_POST, $_COOKIE, $_FILES, $_SERVER];
        // WordPress adds slashes to what arrives, and the library takes them out.
        $_GET = wp_slash($request->query->all());
        $_POST = wp_slash($request->request->all());
        $_COOKIE = wp_slash($request->cookies->all());
        $_FILES = [];
        $_SERVER = wp_slash(array_filter($request->server->all(), is_scalar(...)));
        $GLOBALS['HTTP_RAW_POST_DATA'] = $request->getContent() !== '' ? $request->getContent() : http_build_query($request->request->all());
        $GLOBALS['wp']->query_vars['rest_route'] = $path;
        $GLOBALS['wp_rest_server'] = null;
        $class = static fn (): string => self::class;
        add_filter('wp_rest_server_class', $class);
        // The page of the person who is signed in sends the number that WordPress gave it.
        ob_start();

        try {
            $server = rest_get_server();
            $server->serve_request($path);
        } finally {
            $body = (string) ob_get_clean();
            remove_filter('wp_rest_server_class', $class);
            [$_GET, $_POST, $_COOKIE, $_FILES, $_SERVER] = $before;
            unset($GLOBALS['HTTP_RAW_POST_DATA'], $GLOBALS['wp']->query_vars['rest_route']);
            $GLOBALS['wp_rest_server'] = null;
        }

        return new Response($body, $server->status, $server->sent);
    }

    protected function set_status($code): void
    {
        $this->status = (int) $code;
    }
}
