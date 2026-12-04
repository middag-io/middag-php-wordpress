<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http;

use LogicException;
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
 * factory sets no trusted proxy and reads no `X-Forwarded-*` header.
 *
 * The factory does not classify credentials and sets no credential attribute.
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

    private const array BODY_METHODS = ['PUT', 'PATCH', 'DELETE'];

    /**
     * @param bool                 $honourMethodParameter whether the `_method` form/query parameter may override
     *                                                    the method of a POST. Off by default; the product turns it
     *                                                    on. Symfony keeps this switch process-wide, so turning it
     *                                                    on enables it for every `Request` of the process
     * @param null|resource|string $body                  raw body for contexts without `php://input` (CLI workers,
     *                                                    tests); `null` reads `php://input` lazily
     */
    public function __construct(
        private bool $honourMethodParameter = false,
        private mixed $body = null,
    ) {}

    /**
     * Build the request of the current HTTP call.
     *
     * @throws LogicException before the WordPress `init` action, or when the stored URL option is unusable
     */
    public function fromGlobals(WpSurface $surface): Request
    {
        $this->assertInit();

        $request = new Request(
            wp_unslash($_GET),
            wp_unslash($_POST),
            [],
            wp_unslash($_COOKIE),
            $_FILES,
            $this->withOrigin(wp_unslash($_SERVER), $surface),
            $this->body,
        );

        if ($this->honourMethodParameter) {
            Request::enableHttpMethodParameterOverride();
        }

        $this->parseUrlencodedBody($request);
        $request->attributes->set(self::SURFACE_ATTRIBUTE, $surface->value);

        return $request;
    }

    /**
     * Re-target a physical request at a synthetic route path, keeping its bags.
     */
    public function forRoute(Request $physical, string $path): Request
    {
        $server = $physical->server->all();
        $server['REQUEST_URI'] = $path;

        return $physical->duplicate(null, null, null, null, null, $server);
    }

    /**
     * Convert a REST request. Its bags come from WordPress already unslashed
     * and are not unslashed again; `get_param()` and friends are never called.
     *
     * @throws LogicException before the WordPress `init` action, or when the stored URL option is unusable
     */
    public function fromRestRequest(WP_REST_Request $request): Request
    {
        $this->assertInit();

        $server = wp_unslash($_SERVER);
        $server['REQUEST_METHOD'] = $request->get_method();
        $server = $this->withOrigin($server, WpSurface::Rest);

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
        // The origin, not the client, decides the host.
        $converted->headers->set('host', $server['HTTP_HOST']);

        if ($this->honourMethodParameter) {
            Request::enableHttpMethodParameterOverride();
        }

        return $converted;
    }

    private function assertInit(): void
    {
        if (0 === did_action('init')) {
            throw new LogicException('A request cannot be built before the WordPress "init" action: the superglobals are only slashed after "plugins_loaded".');
        }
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
        $option = WpSurface::Admin === $surface ? 'siteurl' : 'home';
        $url = get_option($option);
        $parts = \is_string($url) ? parse_url($url) : false;

        if (!\is_array($parts) || !isset($parts['host']) || '' === $parts['host']
            || !isset($parts['scheme']) || !\in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            throw new LogicException(sprintf('The stored "%s" option is not an absolute http(s) URL.', $option));
        }

        $https = 'https' === strtolower($parts['scheme']);
        $port = $parts['port'] ?? ($https ? 443 : 80);
        $default = $https ? 443 : 80;

        $server['HTTPS'] = $https ? 'on' : 'off';
        $server['SERVER_NAME'] = $parts['host'];
        $server['SERVER_PORT'] = (string) $port;
        $server['HTTP_HOST'] = $port === $default ? $parts['host'] : $parts['host'] . ':' . $port;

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
        $request->request->replace($data);
    }
}
