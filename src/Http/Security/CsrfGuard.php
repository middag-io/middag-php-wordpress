<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Security;

use Middag\Framework\Http\Middleware\VerifyCsrfMiddleware;
use Middag\WordPress\Http\Contract\ResponseEmitterInterface;
use Middag\WordPress\Http\PhpSapiEmitter;
use Middag\WordPress\Support\SecuritySupport;

/**
 * CSRF guard for the WordPress admin Inertia pipeline.
 *
 * The admin SPA dispatches through a per-component nonce action (see
 * {@see nonceAction()}) over WordPress hooks — not the framework's PSR-15
 * kernel — so the framework's
 * {@see VerifyCsrfMiddleware} (419 + Symfony
 * tokens) does not apply here. This guard enforces the *native* WordPress nonce
 * instead, via {@see SecuritySupport}.
 *
 * Contract:
 *  - Only GET, HEAD and OPTIONS are safe and pass straight through; every other
 *    method (POST, PUT, PATCH, DELETE, an unknown verb) needs the nonce.
 *  - The nonce is read from the `X-WP-Nonce` request header first, then from a
 *    `_wpnonce` body field (classic form posts).
 *  - On a missing/invalid nonce the request is rejected with HTTP 403 and an
 *    Inertia-aware JSON envelope (deliberately *not* 419, which the Inertia
 *    client treats as a session-expired auto-reload).
 *  - The REST/JWT bearer-token surface is untouched: WordPress already
 *    nonce-protects `wp-json` via `X-WP-Nonce` and bearer tokens are not
 *    cookie-bound.
 *
 * Decision/extraction/payload methods are pure and unit-tested; {@see enforce()}
 * is the thin superglobal-reading exit path (mirrors {@see InertiaAdapter}'s
 * untested `exit` branches).
 *
 * @api
 */
final class CsrfGuard
{
    /** HTTP status for a missing/invalid nonce (WordPress-native, not Laravel's 419). */
    public const int STATUS_FORBIDDEN = 403;

    /** Superglobal key for the `X-WP-Nonce` request header. */
    private const string HEADER_KEY = 'HTTP_X_WP_NONCE';

    /** Body field name for the classic-form nonce fallback. */
    private const string BODY_KEY = '_wpnonce';

    /** @var list<string> */
    private const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /**
     * The WordPress nonce action for a host component's admin SPA. Derived from
     * the component name so two plugins in the same request never share a nonce.
     * {@see InertiaAdapter::nonceAction()} builds the same value on the emit side.
     */
    public static function nonceAction(string $component): string
    {
        return $component . '_inertia';
    }

    /**
     * Whether the HTTP method requires a nonce. An allow-list: only GET, HEAD
     * and OPTIONS (case-insensitive) are safe; every other method, including
     * an unknown verb, is treated as state-changing.
     */
    public static function isMutating(string $method): bool
    {
        return !in_array(strtoupper($method), self::SAFE_METHODS, true);
    }

    /**
     * Pull the nonce from the request: `X-WP-Nonce` header first, then the
     * `_wpnonce` body field. Returns null when neither carries a usable value.
     *
     * @param array<string, mixed> $server superglobal-shaped server vars (e.g. $_SERVER)
     * @param array<string, mixed> $body   parsed request body (e.g. $_POST)
     */
    public static function extractNonce(array $server, array $body): ?string
    {
        $header = $server[self::HEADER_KEY] ?? null;
        if (is_string($header) && $header !== '') {
            return $header;
        }

        $field = $body[self::BODY_KEY] ?? null;
        if (is_string($field) && $field !== '') {
            return $field;
        }

        return null;
    }

    /**
     * Decide whether a request may proceed: GET, HEAD and OPTIONS always pass; every
     * other method requires a nonce valid for the component's nonce action (see
     * {@see nonceAction()}).
     */
    public static function isValidRequest(string $method, ?string $nonce, string $nonceAction): bool
    {
        if (!self::isMutating($method)) {
            return true;
        }

        return SecuritySupport::verifyNonce($nonce, $nonceAction);
    }

    /**
     * The Inertia-aware rejection envelope sent with a 403.
     *
     * @return array{message: string, error: string}
     */
    public static function failurePayload(): array
    {
        return [
            'message' => 'Security check failed: missing or invalid nonce.',
            'error' => 'csrf_check_failed',
        ];
    }

    /**
     * Guard the current request, reading method/nonce from PHP superglobals.
     * No-op for safe verbs and valid mutating requests; otherwise emits the
     * 403 envelope and terminates. The host passes the component's nonce action
     * (see {@see nonceAction()}), the same value the SPA received via
     * {@see InertiaAdapter}. Response side-effects go through the injected
     * {@see ResponseEmitterInterface} (default {@see PhpSapiEmitter}); tests pass
     * a recording emitter to assert the reject path in-process.
     */
    public static function enforce(string $nonceAction, ?ResponseEmitterInterface $emitter = null): void
    {
        $emitter ??= new PhpSapiEmitter();

        /** @var array<string, mixed> $server */
        $server = $_SERVER;

        /** @var array<string, mixed> $body */
        $body = $_POST;

        $method = is_string($server['REQUEST_METHOD'] ?? null) ? $server['REQUEST_METHOD'] : 'GET';
        $nonce = self::extractNonce($server, $body);

        if (self::isValidRequest($method, $nonce, $nonceAction)) {
            return;
        }

        self::reject($emitter);
    }

    /**
     * Emit the 403 envelope and terminate, through the injected emitter (which
     * guards headers_sent() and, in tests, throws instead of exiting).
     */
    private static function reject(ResponseEmitterInterface $emitter): never
    {
        $emitter->status(self::STATUS_FORBIDDEN);
        $emitter->header('Content-Type', 'application/json');
        $emitter->write((string) wp_json_encode(self::failurePayload(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR));
        $emitter->terminate();
    }
}
