<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http;

use Closure;
use LogicException;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Symfony\Component\HttpFoundation\Request;
use WP_REST_Request;

/**
 * The single place that turns WordPress request state into a Symfony
 * {@see Request}.
 *
 * WordPress adds slashes to the superglobals `$_GET`, `$_POST`, `$_COOKIE` and
 * `$_SERVER` after `plugins_loaded`, so they are unslashed here and nowhere
 * else. `$_FILES` and the raw body are never slashed by WordPress and are never
 * unslashed. The Symfony global factory is never used.
 *
 * The scheme, host and port of every request come from the stored `home`
 * option (front end and REST) or the stored `siteurl` option (admin), never from
 * `is_ssl()`, `home_url()`, `site_url()` or the client's `Host` header. The
 * factory sets no trusted proxy and removes the `X-Forwarded-Host`,
 * `X-Forwarded-Proto`, `X-Forwarded-Port`, `X-Forwarded-Prefix` and `Forwarded`
 * headers from the request it builds, so the origin does not depend on trusted
 * proxies that other code set process-wide. `X-Forwarded-For` is kept.
 *
 * The factory does not classify credentials and sets no credential attribute.
 * When it holds the authenticator (the container's factory does), it
 * registers the requests of {@see fromGlobals()} and {@see fromRestRequest()}
 * with it ({@see WpAuthenticator::adopt()}), the one object that says which
 * request is stateless. A request of {@see forRoute()}, a request of a factory
 * without the authenticator (the defaults of `WpRouter` and
 * `AdminRouteRegistrar`) and a request built anywhere else are not registered
 * and are never stateless; none of them is a REST request, which is the only
 * kind that can be.
 *
 * @api
 */
final readonly class WpRequestFactory
{
    /**
     * Request attribute holding the {@see WpSurface} value. Set from WordPress
     * state by the factory, never from client input.
     */
    public const string SURFACE_ATTRIBUTE = '_middaglib_wp_surface';

    /**
     * Request attribute holding the original `WP_REST_Request`. Set from
     * WordPress state by the factory, never from client input.
     */
    public const string REST_REQUEST_ATTRIBUTE = '_middaglib_wp_rest_request';

    private const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'QUERY'];

    private const array BODY_METHODS = ['PUT', 'PATCH', 'DELETE'];

    private const array FORWARDED_SERVER_KEYS = [
        'HTTP_X_FORWARDED_HOST',
        'HTTP_X_FORWARDED_PROTO',
        'HTTP_X_FORWARDED_PORT',
        'HTTP_X_FORWARDED_PREFIX',
        'HTTP_FORWARDED',
    ];

    private const array FORWARDED_HEADERS = [
        'x-forwarded-host',
        'x-forwarded-proto',
        'x-forwarded-port',
        'x-forwarded-prefix',
        'forwarded',
    ];

    /**
     * @param bool                 $honourMethodParameter whether the `_method` form/query parameter may override the method of a
     *                                                    POST. Off by default; the plugin turns it on. It works per request: the
     *                                                    factory copies `_method` into the `X-HTTP-Method-Override` header of the
     *                                                    request it builds and never touches Symfony's process-wide switch
     * @param null|WpAuthenticator $authenticator         the authenticator that adopts the requests of fromGlobals() and fromRestRequest(); null adopts none
     */
    public function __construct(
        private bool $honourMethodParameter = false,
        private ?WpAuthenticator $authenticator = null,
    ) {}

    /**
     * Build the request of the current HTTP call.
     *
     * @throws LogicException before the WordPress `init` action, or when the stored URL option is unusable
     */
    public function fromGlobals(WpSurface $surface): Request
    {
        $this->assertInit();

        $get = wp_unslash($_GET);
        $post = wp_unslash($_POST);
        $server = $this->withOrigin(wp_unslash($_SERVER), $surface);

        // The raw body (null) is read lazily from php://input.
        $request = new Request(
            $get,
            $post,
            [],
            wp_unslash($_COOKIE),
            $_FILES,
            $this->withMethodOverride($server, $post, $get),
        );

        $this->parseUrlencodedBody($request);
        $request->attributes->set(self::SURFACE_ATTRIBUTE, $surface->value);
        $this->authenticator?->adopt($request);

        return $request;
    }

    /**
     * The route and method of the REST request WordPress serves in this
     * request, as `rest_api_loaded()` and `WP_REST_Server::serve_request()`
     * build them: the `rest_route` query variable without a trailing slash
     * (`/` when empty), and the method of the request line, replaced by
     * `$_GET['_method']` or else the `X-HTTP-Method-Override` header. Null
     * when WordPress has no REST route for this request.
     *
     * @internal the REST kernel tells the outermost dispatch from a nested one
     *           made before it (WP-011, "Serving plugin")
     *
     * @return null|array{route: string, method: string}
     */
    public static function servedRestRoute(): ?array
    {
        $wp = $GLOBALS['wp'] ?? null;
        $route = \is_object($wp) && isset($wp->query_vars) && \is_array($wp->query_vars) ? ($wp->query_vars['rest_route'] ?? null) : null;

        if (!\is_string($route) || $route === '') {
            return null;
        }

        $route = untrailingslashit($route);
        $method = $_GET['_method'] ?? $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ?? $_SERVER['REQUEST_METHOD'] ?? null;

        if (!\is_string($method) || $method === '') {
            return null;
        }

        return ['route' => $route === '' ? '/' : $route, 'method' => strtoupper($method)];
    }

    /**
     * Re-target a physical request at a synthetic route path, keeping its bags.
     * The routed request has no script path, so its base URL is empty and its
     * path info is the path, whatever the path spells. Its request URI stays
     * the one the browser requested, with its query (`/wp-admin/admin.php?page=acme&route=/tickets/new&step=2`):
     * the framework writes it as the `url` of an Inertia page, which the
     * client puts in the address bar and requests again (WP-007).
     * With `$method`, the request carries that method (the one the caller
     * dispatches), so the factory stays the one place that writes the server
     * bag of a request; a method override header of the physical request still
     * applies on top of a POST, as Symfony does. Null keeps the physical method.
     */
    public function forRoute(Request $physical, string $path, ?string $method = null): Request
    {
        $server = $physical->server->all();
        $server['REQUEST_URI'] = $path;

        // No script path: Symfony derives the base URL from the script's
        // name and strips it from the request URI, so a path that names the
        // script (`/x/wp-admin/admin.php/...`) or its directory would be read
        // as the path after the strip. With an empty script path the base
        // URL is empty and the path info is the path itself. The IIS rewrite
        // keys would replace the request URI.
        $server['SCRIPT_NAME'] = '';
        $server['PHP_SELF'] = '';
        $server['SCRIPT_FILENAME'] = '';
        unset($server['ORIG_SCRIPT_NAME'], $server['IIS_WasUrlRewritten'], $server['UNENCODED_URL'], $server['ORIG_PATH_INFO']);

        if (null !== $method) {
            $server['REQUEST_METHOD'] = strtoupper($method);
        }

        $routed = $physical->duplicate(null, null, null, null, null, $server);

        // Symfony reads the path info and the base URL from the route path,
        // as before, and keeps them; only then does the request URI become
        // the browser's.
        $routed->getPathInfo();
        $routed->getBaseUrl();
        $this->keepRequestUri($routed, $physical->getRequestUri());

        return $routed;
    }

    /**
     * Convert a REST request. Its bags come from WordPress already unslashed
     * and are not unslashed again; `get_param()` and friends are never called.
     *
     * A method written in the request never turns a write into a read:
     * WordPress routes a POST with `?_method=GET` as a GET, and the request
     * built here stays the POST the client sent, so its origin is checked.
     *
     * @throws LogicException before the WordPress `init` action, or when the stored URL option is unusable
     */
    public function fromRestRequest(WP_REST_Request $request): Request
    {
        $this->assertInit();

        $server = wp_unslash($_SERVER);
        $write = $this->writeSentAs($request->get_method());
        $server['REQUEST_METHOD'] = $write ?? $request->get_method();
        $server = $this->withOrigin($server, WpSurface::Rest);

        if ($write === null) {
            $server = $this->withMethodOverride($server, $request->get_body_params(), $request->get_query_params());
        } else {
            unset($server['HTTP_X_HTTP_METHOD_OVERRIDE']);
        }

        // Route captures first: the two reserved attributes below can never
        // be shadowed by a capture, and a capture can never be shadowed by a
        // query or body key (those live in their own bags).
        $attributes = $request->get_url_params();
        $attributes[self::SURFACE_ATTRIBUTE] = WpSurface::Rest->value;
        $attributes[self::REST_REQUEST_ATTRIBUTE] = $request;

        $converted = new Request(
            $request->get_query_params(),
            $request->get_body_params(),
            $attributes,
            wp_unslash($_COOKIE),
            $request->get_file_params(),
            $server,
            $request->get_body(),
        );

        $headers = [];

        foreach ($request->get_headers() as $name => $values) {
            $headers[str_replace('_', '-', (string) $name)] = $values;
        }

        $converted->headers->replace($headers);

        foreach (self::FORWARDED_HEADERS as $name) {
            $converted->headers->remove($name);
        }

        if ($write !== null) {
            $converted->headers->remove('X-HTTP-Method-Override');
        }

        // The origin, not the client, decides the host.
        $converted->headers->set('host', $server['HTTP_HOST']);

        if (isset($server['HTTP_X_HTTP_METHOD_OVERRIDE']) && $this->honourMethodParameter && 'POST' === $converted->getRealMethod()) {
            $converted->headers->set('X-HTTP-Method-Override', $server['HTTP_X_HTTP_METHOD_OVERRIDE']);
        }

        $this->authenticator?->adopt($converted);

        return $converted;
    }

    /**
     * The origin of a surface: scheme, host and port of the stored `siteurl`
     * option (admin) or `home` option (front end and REST). Never `is_ssl()`,
     * a URL filter or the client's `Host` header, so a forged header and a TLS
     * proxy that leaves `is_ssl()` false change nothing. The router's default
     * context reads the same origin.
     *
     * @return array{scheme: 'http'|'https', host: string, port: int}
     *
     * @throws LogicException when the stored option is not an absolute http(s) URL
     */
    public function origin(WpSurface $surface): array
    {
        $option = WpSurface::Admin === $surface ? 'siteurl' : 'home';
        $url = get_option($option);
        $parts = \is_string($url) ? parse_url($url) : false;

        if (!\is_array($parts) || !isset($parts['host']) || '' === $parts['host']
            || !isset($parts['scheme']) || !\in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            throw new LogicException(sprintf('The stored "%s" option is not an absolute http(s) URL.', $option));
        }

        $scheme = 'https' === strtolower($parts['scheme']) ? 'https' : 'http';

        return [
            'scheme' => $scheme,
            'host' => $parts['host'],
            'port' => $parts['port'] ?? ('https' === $scheme ? 443 : 80),
        ];
    }

    /**
     * Set the routed request's request URI to the browser's. Symfony derives
     * it from the server bag and has no setter, so it is written in the scope
     * of the Request class, once, on the copy this factory just made, after
     * the path info and the base URL were read from the route path.
     */
    private function keepRequestUri(Request $routed, string $requestUri): void
    {
        $write = Closure::bind(static function (Request $request) use ($requestUri): void {
            $request->requestUri = $requestUri;
        }, null, Request::class);

        $write($routed);
    }

    private function assertInit(): void
    {
        if (0 === did_action('init')) {
            throw new LogicException('A request cannot be built before the WordPress "init" action: the superglobals are only slashed after "plugins_loaded".');
        }
    }

    /**
     * The physical method of a write that names a safe method in itself, or
     * null. WordPress takes the name from `$_GET['_method']` or else from the
     * `X-HTTP-Method-Override` header, whatever the physical method. A request
     * a plugin makes by itself (`rest_do_request()`) names none.
     */
    private function writeSentAs(string $method): ?string
    {
        $physical = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $named = $_GET['_method'] ?? $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ?? null;

        if (!\is_string($named) || \in_array($physical, self::SAFE_METHODS, true)) {
            return null;
        }

        $method = strtoupper($method);

        return $method === strtoupper($named) && \in_array($method, self::SAFE_METHODS, true) ? $physical : null;
    }

    /**
     * When the plugin honours `_method` and the real method is POST, copy the
     * parameter (request bag first, then query) into the override header of
     * this request's server bag. Symfony's process-wide switch is never used.
     *
     * @param array<string, mixed> $server
     * @param array<mixed>         $request
     * @param array<mixed>         $query
     *
     * @return array<string, mixed>
     */
    private function withMethodOverride(array $server, array $request, array $query): array
    {
        if (!$this->honourMethodParameter || 'POST' !== strtoupper((string) ($server['REQUEST_METHOD'] ?? ''))) {
            return $server;
        }

        // As in Symfony, a client X-HTTP-Method-Override header wins over _method.
        if (isset($server['HTTP_X_HTTP_METHOD_OVERRIDE'])) {
            return $server;
        }

        $value = $request['_method'] ?? $query['_method'] ?? null;

        if (\is_string($value)) {
            $server['HTTP_X_HTTP_METHOD_OVERRIDE'] = $value;
        }

        return $server;
    }

    /**
     * Fill HTTPS, SERVER_NAME, SERVER_PORT and HTTP_HOST from the stored URL.
     *
     * @param array<string, mixed> $server
     *
     * @return array<string, mixed>
     */
    private function withOrigin(array $server, WpSurface $surface): array
    {
        ['scheme' => $scheme, 'host' => $host, 'port' => $port] = $this->origin($surface);
        $https = 'https' === $scheme;
        $default = $https ? 443 : 80;

        $server['HTTPS'] = $https ? 'on' : 'off';
        $server['SERVER_NAME'] = $host;
        $server['SERVER_PORT'] = (string) $port;
        $server['HTTP_HOST'] = $port === $default ? $host : $host . ':' . $port;

        // Whatever trusted proxies other code set process-wide, the origin never follows a forwarded header.
        foreach (self::FORWARDED_SERVER_KEYS as $key) {
            unset($server[$key]);
        }

        return $server;
    }

    /**
     * PUT, PATCH and DELETE bodies are not in `$_POST`: parse an urlencoded
     * body into the request bag. The body is raw, so it is not unslashed.
     */
    private function parseUrlencodedBody(Request $request): void
    {
        if (!\in_array($request->getRealMethod(), self::BODY_METHODS, true)) {
            return;
        }

        $type = strtolower(trim(explode(';', (string) $request->headers->get('CONTENT_TYPE', ''))[0]));

        if ('application/x-www-form-urlencoded' !== $type) {
            return;
        }

        parse_str($request->getContent(), $data);

        // parse_str() keys a numeric field name as an int; the input bag is
        // keyed by string.
        $parsed = [];

        foreach ($data as $key => $value) {
            $parsed[(string) $key] = $value;
        }

        $request->request->replace($parsed);
    }
}
