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

use Middag\Framework\Http\DefaultExceptionRenderer;
use Middag\Framework\Http\ValidationErrorSerializer;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\WordPress\Logging\TraceFormatter;
use Middag\WordPress\Runtime\WpDebug;
use stdClass;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The framework's exception renderer on WordPress (WP-009, rules 1 to 4).
 *
 * - A JSON client (every REST request) gets the framework envelope.
 * - A browser request in the admin gets the markup of an admin notice, so
 *   the error sits inside the admin chrome.
 * - Any other browser request gets a minimal document in the style of
 *   `wp_die()`; a 401 there is a `302` to the login page, back to the path
 *   and query of the request, never to a header value.
 *
 * The parent holds debug off, so it never adds a detail of its own and a
 * 5xx message is always the generic one. The detail of a 5xx (class, file,
 * message and a trace with no argument values) is added only when
 * `WpDebug::$displayEnabled`, read in the request; a 4xx never carries it.
 * The renderer returns a response and nothing else, and every error response
 * is `no-store`.
 *
 * @internal
 */
final readonly class WpExceptionRenderer extends DefaultExceptionRenderer
{
    /**
     * @param WpDebug                        $debug      read in the request, so a change of `WP_DEBUG_DISPLAY` needs no recompile; a separate slot from the parent's private debug switch, which stays off
     * @param null|ValidationErrorSerializer $serializer the container's serializer; the framework's standalone one when null
     * @param null|ViolationKeyMap           $keyMap     the container's violation key map; the default map when null
     */
    public function __construct(
        private WpDebug $debug,
        ?ValidationErrorSerializer $serializer = null,
        ?ViolationKeyMap $keyMap = null,
    ) {
        parent::__construct(null, $serializer, $keyMap);
    }

    public function render(
        Throwable $throwable,
        Request $request,
        int $statusCode,
        string $errorCode,
        string $message,
        bool $isJson,
    ): Response {
        $admin = $this->inAdminBrowser($request);

        if ($statusCode === Response::HTTP_UNAUTHORIZED && !$isJson && !self::wantsProblem($request) && !$admin) {
            $response = new RedirectResponse(wp_login_url($this->redirectTarget($request)), Response::HTTP_FOUND);
        } elseif (!$isJson && !self::wantsProblem($request)) {
            $response = $this->html($throwable, $statusCode, $message, $admin);
        } else {
            $response = parent::render($throwable, $request, $statusCode, $errorCode, $message, $isJson);

            // Decoded as objects, so an empty one stays `{}`.
            $body = $response instanceof JsonResponse ? json_decode((string) $response->getContent()) : null;

            if ($response instanceof JsonResponse && $body instanceof stdClass) {
                $body->request = WpRequestId::current();

                if ($isJson && !self::wantsProblem($request) && $this->showsDetail($statusCode)) {
                    $body->debug = [
                        'message' => $throwable->getMessage(),
                        'exception' => $throwable::class,
                        'file' => $throwable->getFile() . ':' . $throwable->getLine(),
                        'trace' => TraceFormatter::format($throwable),
                    ];
                }

                $response->setData($body);
            }
        }

        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * The admin notice fragment in the admin, the `wp_die()`-style document
     * elsewhere; the message escaped, and the detail of a 5xx when the
     * display is on.
     */
    protected function renderHtmlPage(Throwable $throwable, int $statusCode, string $message): Response
    {
        return $this->html($throwable, $statusCode, $message, $this->inAdminBrowser(null));
    }

    private function html(Throwable $throwable, int $statusCode, string $message, bool $admin): Response
    {
        // The parent's rule: a 5xx never shows its own message.
        if ($statusCode >= Response::HTTP_INTERNAL_SERVER_ERROR) {
            $message = $statusCode === Response::HTTP_INTERNAL_SERVER_ERROR ? 'Server Error' : (Response::$statusTexts[$statusCode] ?? 'Server Error');
        }

        $text = '<p>' . $this->escape($message) . '</p><p><code>' . $this->escape(WpRequestId::current()) . '</code></p>';

        if ($this->showsDetail($statusCode)) {
            $text .= '<pre>' . $this->escape($throwable::class . ': ' . $throwable->getMessage() . "\n" . TraceFormatter::format($throwable)) . '</pre>';
        }

        $body = $admin
            ? '<div class="notice notice-error">' . $text . '</div>'
            : '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width"><meta name="robots" content="noindex,nofollow"><title>' . $this->escape($message) . '</title></head><body id="error-page"><div class="wp-die-message">' . $text . '</div></body></html>';

        return new Response($body, $statusCode, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    /**
     * Whether a response with this status carries the detail: a 5xx, with
     * the display of the request on.
     */
    private function showsDetail(int $statusCode): bool
    {
        return $statusCode >= Response::HTTP_INTERNAL_SERVER_ERROR && $this->debug->displayEnabled;
    }

    /**
     * A browser request of the admin: the admin entry built the request
     * (`WpRequestFactory`'s surface), or `is_admin()` and not an Ajax call.
     */
    private function inAdminBrowser(?Request $request): bool
    {
        if ($request?->attributes->get(WpRequestFactory::SURFACE_ATTRIBUTE) === WpSurface::Admin->value) {
            return true;
        }

        return \function_exists('is_admin') && is_admin() && (!\function_exists('wp_doing_ajax') || !wp_doing_ajax());
    }

    /**
     * The URL the browser requested, path and query, from the request's own
     * URI: never a forwarded header or a referer. On a routed request it is
     * the physical URL, not the route path (WpRequestFactory::forRoute()), so
     * a site in a subdirectory, or the admin page, comes back to itself.
     */
    private function redirectTarget(Request $request): string
    {
        return $request->getRequestUri();
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
