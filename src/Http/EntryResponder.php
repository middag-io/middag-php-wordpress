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

use Closure;
use Middag\Framework\Exception\ErrorCode;
use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Http\Request\ExpectsJson;
use Middag\Framework\Observability\RequestId;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Throwable;

/**
 * The errors and the emission of the admin and the front entries: an error
 * the entry answers before the kernel runs is rendered by the framework
 * renderer the kernel renders its own errors with, with the `Vary: X-Inertia`
 * the kernel's Inertia listener adds to every kernel response, so a client
 * sees one vocabulary; a response leaves through the entry's
 * {@see WpResponseEmitter}, and the entry ends the request after the emit and
 * the kernel's terminate (WP-007, rule 13).
 *
 * @internal
 */
final readonly class EntryResponder
{
    /** @var Closure(): never */
    private Closure $end;

    /**
     * @param null|Closure(): never $end ends the request; `exit` by default, a closure that throws in a test
     */
    public function __construct(
        private ExceptionRendererInterface $renderer,
        private WpResponseEmitter $emitter,
        ?Closure $end = null,
    ) {
        $this->end = $end ?? static function (): never {
            exit;
        };
    }

    /**
     * An error rendered by the kernel's renderer, with its `Vary`.
     */
    public function rendered(Throwable $throwable, Request $request, int $status, string $code, string $message): Response
    {
        $response = $this->renderer->render($throwable, $request, $status, $code, $message, ExpectsJson::check($request));
        $vary = $response->getVary();

        if (!\in_array('X-Inertia', $vary, true)) {
            $vary[] = 'X-Inertia';
            $response->setVary($vary);
        }

        // The kernel did not answer, so its listener did not say the id.
        $response->headers->set(RequestId::HEADER, WpRequestId::current());

        return $response;
    }

    /**
     * The router's not-found error (a `NotFoundHttpException` over a
     * `ResourceNotFoundException`) with the status, code and text the
     * kernel's exception listener gives the router's 404.
     */
    public function notFound(Request $request): Response
    {
        $exception = new NotFoundHttpException('No route found.', new ResourceNotFoundException('No route found.'));

        return $this->rendered($exception, $request, Response::HTTP_NOT_FOUND, ErrorCode::resolve(Response::HTTP_NOT_FOUND), Response::$statusTexts[Response::HTTP_NOT_FOUND]);
    }

    /**
     * The router's method-not-allowed error, with its `Allow` header.
     */
    public function methodNotAllowed(Request $request, MethodNotAllowedException $previous): Response
    {
        $exception = new MethodNotAllowedHttpException($previous->getAllowedMethods(), 'No route found: Method Not Allowed.', $previous);
        $response = $this->rendered($exception, $request, Response::HTTP_METHOD_NOT_ALLOWED, ErrorCode::resolve(Response::HTTP_METHOD_NOT_ALLOWED), Response::$statusTexts[Response::HTTP_METHOD_NOT_ALLOWED]);
        $response->headers->add($exception->getHeaders());

        return $response;
    }

    /**
     * The kernel's 500, for a failure the entry caught outside the kernel.
     */
    public function serverError(Throwable $throwable, Request $request): Response
    {
        return $this->rendered($throwable, $request, Response::HTTP_INTERNAL_SERVER_ERROR, ErrorCode::resolve(Response::HTTP_INTERNAL_SERVER_ERROR), 'Server Error');
    }

    /**
     * Status, headers and cookies, through the emitter's replace policy.
     */
    public function head(Response $response): void
    {
        $this->emitter->emitHeaders($response);
    }

    /**
     * The body, through `sendContent()`, so a streamed or file body streams.
     */
    public function body(Response $response): void
    {
        $this->emitter->emitBody($response);
    }

    /**
     * The kept render inside the admin shell, through the emitter built for
     * the shell: the headers left on `admin_init` and WordPress printed the
     * admin header since, so the headers-already-sent state is logged at
     * `debug` and the body goes out (WP-007, rule 13).
     */
    public function shell(Response $response): void
    {
        $this->emitter->forAdminShell()->emit($response);
    }

    /**
     * End the request, after the emit and the kernel's terminate.
     */
    public function end(): never
    {
        ($this->end)();
    }
}
