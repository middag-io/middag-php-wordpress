<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Response;

use Middag\Framework\Exception\ErrorCode;
use Middag\Framework\Http\Response\ErrorEnvelope;
use Middag\Framework\Observability\RequestId;
use Middag\WordPress\Http\WpRequestId;
use WP_REST_Response;

/**
 * Standardized REST response envelope.
 *
 * A success has `success`, `data`, `meta`, `message` and `errors` (null). An error
 * has the envelope of every other error of the plugin: `success` (false), `error`
 * (the code), `message` and `request`, with `errors` by field and `detail` when
 * there is one.
 *
 * The codes of the errors are the framework's, one table for every host
 * ({@see ErrorCode}): `validation_failed` (422), `unauthorized` (401), `forbidden`
 * (403), `not_found` (404), `conflict` (409), `rate_limited` (429) and
 * `server_error` (500).
 *
 * Every error also says the id of the request, in `request` and in the
 * header `X-Request-Id`. The lines of the log of the plugin have the same id.
 *
 * @api
 */
final class RestResponse
{
    public const string ERR_VALIDATION = ErrorCode::VALIDATION_FAILED;

    public const string ERR_AUTHENTICATION = ErrorCode::UNAUTHORIZED;

    public const string ERR_AUTHORIZATION = ErrorCode::FORBIDDEN;

    public const string ERR_NOT_FOUND = ErrorCode::NOT_FOUND;

    public const string ERR_CONFLICT = ErrorCode::CONFLICT;

    public const string ERR_RATE_LIMIT = ErrorCode::RATE_LIMITED;

    public const string ERR_INTERNAL = ErrorCode::SERVER_ERROR;

    // -------------------------------------------------------------------------
    // Success responses
    // -------------------------------------------------------------------------

    public static function success(mixed $data = null, int $status = 200, ?string $message = null): WP_REST_Response
    {
        return new WP_REST_Response([
            'success' => true,
            'data' => $data,
            'meta' => null,
            'message' => $message,
            'errors' => null,
        ], $status);
    }

    public static function paginated(array $data, int $total, int $perPage, int $currentPage): WP_REST_Response
    {
        return new WP_REST_Response([
            'success' => true,
            'data' => $data,
            'meta' => [
                'page' => $currentPage,
                'per_page' => $perPage,
                'total' => $total,
                'pages' => $perPage > 0 ? (int) ceil($total / $perPage) : 0,
            ],
            'message' => null,
            'errors' => null,
        ], 200);
    }

    public static function created(mixed $data = null, ?string $message = null): WP_REST_Response
    {
        return self::success($data, 201, $message);
    }

    public static function noContent(): WP_REST_Response
    {
        return new WP_REST_Response(null, 204);
    }

    // -------------------------------------------------------------------------
    // Error responses
    // -------------------------------------------------------------------------

    /**
     * Generic error. Prefer the semantic helpers below.
     *
     * @param null|array<array-key, mixed> $errors what is wrong, by field
     * @param null|string                  $detail more about the error, for who reads the answer
     */
    public static function error(
        string $code,
        string $message,
        int $status = 400,
        ?array $errors = null,
        ?string $detail = null,
    ): WP_REST_Response {
        $request = WpRequestId::current();

        return new WP_REST_Response(
            ErrorEnvelope::body($code, $message)
            + ['request' => $request]
            + ($errors === null ? [] : ['errors' => $errors])
            + ($detail === null || $detail === '' ? [] : ['detail' => $detail]),
            $status,
            [RequestId::HEADER => $request],
        );
    }

    /** 401 — Missing, invalid, or expired token. */
    public static function unauthorized(string $message = 'Unauthorized.', string $detail = ''): WP_REST_Response
    {
        return self::error(self::ERR_AUTHENTICATION, $message, 401, detail: $detail);
    }

    /** 403 — Authenticated but no permission. */
    public static function forbidden(string $message = 'Access denied.', string $detail = ''): WP_REST_Response
    {
        return self::error(self::ERR_AUTHORIZATION, $message, 403, detail: $detail);
    }

    /** 404 — Resource not found. */
    public static function notFound(string $message = 'Resource not found.'): WP_REST_Response
    {
        return self::error(self::ERR_NOT_FOUND, $message, 404);
    }

    /** 409 — State conflict. */
    public static function conflict(string $message, string $detail = ''): WP_REST_Response
    {
        return self::error(self::ERR_CONFLICT, $message, 409, detail: $detail);
    }

    /** 422 — Input validation failed. */
    public static function validationError(array $fields, string $message = 'Validation failed.'): WP_REST_Response
    {
        return self::error(self::ERR_VALIDATION, $message, 422, $fields);
    }

    /** 429 — Rate limit exceeded. Sets Retry-After header. */
    public static function rateLimit(string $message = 'Rate limit exceeded.', int $retryAfter = 60): WP_REST_Response
    {
        $response = self::error(
            self::ERR_RATE_LIMIT,
            $message,
            429,
            detail: sprintf('Try again in %d seconds.', $retryAfter),
        );
        $response->header('Retry-After', (string) $retryAfter);

        return $response;
    }

    /** 500 — Unexpected internal error. */
    public static function internalError(string $message = 'Internal server error.'): WP_REST_Response
    {
        return self::error(self::ERR_INTERNAL, $message, 500);
    }
}
