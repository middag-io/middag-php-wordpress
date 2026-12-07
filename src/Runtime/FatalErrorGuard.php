<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Runtime;

use Closure;
use Middag\Framework\Http\FatalErrorHandler;
use Middag\Framework\Kernel\ShutdownCleanup;
use Middag\Framework\Observability\Contract\ProfileCollectorInterface;
use Middag\WordPress\Http\Emission\PhpSapi;
use Middag\WordPress\Http\Emission\SapiInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * The fatal error guard of WP-009 rule 16. Only the serving plugin registers
 * the framework's `ShutdownCleanup` and this guard, once per process
 * ({@see WpKernel::claimShutdownGuard()}), from the main request its entry
 * hands the kernel: a guest plugin's sub-request never does.
 *
 * WordPress registers its own fatal handler first (`wp-settings.php`) and
 * owns recovery mode. When it is enabled (`wp_is_fatal_error_handler_enabled()`)
 * the guard only writes the framework's log line with its reference, so one
 * body leaves; when it is disabled the guard writes the framework's 500, if
 * headers are not sent. The detail follows `WpDebug::$displayEnabled`, read at
 * shutdown, so changing `WP_DEBUG_DISPLAY` needs no recompile.
 *
 * @internal
 */
final class FatalErrorGuard
{
    /** The fatal error types, as the framework's handler reads them. */
    private const int FATAL_MASK = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR;

    private readonly SapiInterface $sapi;

    /** @var array<string, mixed> the server bag of the main request, read when the guard was registered */
    private array $server = [];

    /**
     * @param null|Closure(callable): void $onShutdown @internal test seam: registers the shutdown callback; `register_shutdown_function` by default
     * @param null|SapiInterface           $sapi       @internal test seam: the header side of the SAPI; PHP's own by default
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ShutdownCleanup $cleanup,
        private readonly ?ProfileCollectorInterface $profile = null,
        private readonly ?Closure $onShutdown = null,
        ?SapiInterface $sapi = null,
    ) {
        $this->sapi = $sapi ?? new PhpSapi();
    }

    /**
     * `kernel.request` of the plugin's kernel, first of all: the serving
     * plugin's main request registers the guard once per process.
     */
    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !WpKernel::claimShutdownGuard()) {
            return;
        }

        $this->server = $event->getRequest()->server->all();
        $this->cleanup->register();
        ($this->onShutdown ?? register_shutdown_function(...))($this->handleShutdown(...));
    }

    /**
     * The shutdown callback: report a fatal error and, when WordPress's own
     * handler is off and headers can still be sent, answer the framework's 500.
     *
     * @param null|array{type: int, message: string, file: string, line: int} $error  the last error; `error_get_last()` by default
     * @param null|array<string, mixed>                                       $server the request metadata; the main request's server bag by default
     */
    public function handleShutdown(?array $error = null, ?array $server = null): void
    {
        $error ??= error_get_last();

        if ($error === null || ($error['type'] & self::FATAL_MASK) === 0) {
            return;
        }

        // An "Uncaught …" fatal carries PHP's stack trace, with argument
        // values when zend.exception_ignore_args is off: keep the first line.
        $error['message'] = explode("\nStack trace:", $error['message'], 2)[0];
        $handler = new FatalErrorHandler($this->logger, $this->profile, WpDebug::fromConstants()->displayEnabled);
        $reference = strtoupper(bin2hex(random_bytes(4)));
        $handler->report($error, $reference);

        if (wp_is_fatal_error_handler_enabled() || $this->sapi->headersSentAt() !== null) {
            return;
        }

        [$status, $contentType, $body] = $handler->buildResponse($error, $reference, $handler->serverWantsJson($server ?? $this->server));
        $protocol = \function_exists('wp_get_server_protocol') ? wp_get_server_protocol() : 'HTTP/1.1';
        $this->sapi->statusLine($protocol . ' ' . $status . ' Internal Server Error', $status);
        $this->sapi->header('Content-Type: ' . $contentType, true, $status);
        $this->sapi->header('Cache-Control: no-store', true, $status);

        echo $body;
    }
}
