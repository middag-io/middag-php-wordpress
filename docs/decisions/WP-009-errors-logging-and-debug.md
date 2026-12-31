---
title: 'Errors, logging and debug on WordPress: WpExceptionRenderer, an error-log PSR-3 logger behind the framework redaction, actor and origin resolvers, debug from WP_DEBUG only'
status: accepted
date: 2026-12-04
last-updated: 2026-12-28
lang: en
domains: [wordpress, errors, logging, debug, security]
deciders: [leadership]
decision: 'WordPress renders failures through WpExceptionRenderer (the framework ExceptionRendererInterface, a JSON envelope, an admin notice or a wp_die-style document, never an exit), logs every failure once through Symfony ErrorListener into FailSafeLogger(RedactingLogger(WpErrorLogLogger)) with WordPress actor and origin resolvers and trace frames without argument values, and turns debug on only from WP_DEBUG, never from WP_DEBUG_DISPLAY alone.'
related: [middag-php-framework:FW-001, middag-php-framework:FW-010, middag-php-framework:FW-015, middag-php-framework:FW-016, middag-php-framework:FW-022, middag-php-framework:FW-024, middag-php-framework:FW-025, middag-php-moodle:MDL-028, WP-003, WP-007, WP-008, WP-010, WP-011]
enforced_by:
  mdgstan: []
  docs: []
---

# WP-009: Errors, logging and debug on WordPress: WpExceptionRenderer, an error-log PSR-3 logger behind the framework redaction, actor and origin resolvers, debug from WP_DEBUG only

## Context

FW-010 makes Symfony's `ErrorListener` (controller `null`) the one place that converts a throwable to a status and writes the one log line of a failure, and the framework's `ExceptionRendererInterface` the one place that turns it into a body. FW-025 fixes the logger chain `FailSafeLogger(RedactingLogger(inner))`. FW-015 lists the logging ports (`ActorResolverInterface`, `OriginResolverInterface`, `SecretRedactorInterface`) and says an adapter supplies its own actor and origin. A host binds the `inner` logger, the renderer, the debug decision and the two resolvers. This record fixes them for WordPress.

What the adapter holds before this record:

- **No renderer.** No class in `src/` implements `ExceptionRendererInterface`. A REST failure is a hand-built `WP_Error` (`src/Http/WpRestKernel.php:128`, `:272`), and the admin and page kernels have no error body of their own.
- **Several ways to reach a logger.** `src/Support/LogSupport.php:53-68` resolves the container's `LoggerInterface`, then a `LoggerFactory` (a rotating file per module and channel), then `ErrorLogFallbackLogger`. `src/Mail/EmailSender.php:29` and `src/Mail/EmailTemplate.php:27` default to `new ErrorLogFallbackLogger()`, and `src/Runtime/Loader/WpHookfileLoader.php:60` defaults to `NullLogger`. Nothing binds a redactor, an actor resolver or an origin resolver, so a record that reaches a logger is not redacted.
- **Exceptions flattened to strings.** `src/Cron/CronHandler.php:52-53` logs `$throwable->getMessage()` inside a formatted string, so the exception object, its class and its trace never reach the logger.
- **No debug decision.** No code under `src/` reads `WP_DEBUG` or `WP_DEBUG_DISPLAY`.

WordPress facts that shape the design:

- **One process, several plugins.** Every framework-based plugin in a request has its own kernel and container (FW-016, FW-022). The logger, the renderer and the resolvers are per container, and none is a process-wide slot.
- **The log is the PHP error log.** `wp_debug_mode()` turns `log_errors` on and points `error_log` at `wp-content/debug.log` when `WP_DEBUG_LOG` is set (`wp-includes/load.php:622-632`). A file written by the library under `wp-content/uploads` is reachable by URL, so the adapter writes through `error_log()` and creates no log file.
- **`trigger_error()` prints.** `wp_trigger_error()` (`wp-includes/functions.php:6091`) ends in `trigger_error()`, which `display_errors` can echo into the page. A logger that raises PHP errors echoes records, with traces, into a response that is already being built.
- **`WP_DEBUG_DISPLAY` is not `WP_DEBUG`.** `WP_DEBUG_DISPLAY` defaults to `true` (`wp-includes/default-constants.php:104-105`) and is read only inside the `WP_DEBUG` branch (`wp-includes/load.php:613-619`). `null` means "use the global `display_errors`". WordPress forces `display_errors` off for REST, Ajax and JSON requests (`wp-includes/load.php:642-647`).
- **`wp_die()` exits.** `wp_die()` picks a handler by request type (`wp-includes/functions.php:3787-3830`) and the default handler prints a full document and terminates (`:3855`, markup at `:4034`). A renderer that returns a `Response` cannot call it.
- **WordPress has its own fatal handler.** `wp_register_fatal_error_handler()` runs at `wp-settings.php:69` and installs `WP_Fatal_Error_Handler` (`wp-includes/class-wp-fatal-error-handler.php:20`, `handle()` at `:31`), which prints the "critical error" page and feeds recovery mode.
- **PHP puts argument values in a trace.** `Throwable::getTraceAsString()` prints frame arguments unless `zend.exception_ignore_args` is on, and Monolog's `LineFormatter` uses it (`monolog/monolog` 3.10.0 `src/Monolog/Formatter/LineFormatter.php:290-292`). A frame that held a nonce, a password or an application password then lands in the log.
- **Several kinds of entry.** A line can come from a web page, an admin page, REST (`REST_REQUEST`, `wp-includes/rest-api.php:457`), Ajax (`wp_doing_ajax()`, `wp-includes/load.php:1745`), WP-Cron (`wp_doing_cron()`, `:1781`), WP-CLI, or a queued task. Only the entry says which.

## Decision

### Rendering

1. `Middag\WordPress\Http\WpExceptionRenderer` (`final readonly class WpExceptionRenderer extends Middag\Framework\Http\DefaultExceptionRenderer`, `@api`) is the adapter's `ExceptionRendererInterface`.

   ```php
   public function __construct(WpDebug $debug, ?ValidationErrorSerializer $serializer = null, ?ViolationKeyMap $keyMap = null);

   public function render(
       Throwable $throwable,
       Symfony\Component\HttpFoundation\Request $request,
       int $statusCode,
       string $errorCode,
       string $message,
       bool $isJson,
   ): Symfony\Component\HttpFoundation\Response;

   protected function renderHtmlPage(Throwable $throwable, int $statusCode, string $message): Symfony\Component\HttpFoundation\Response;
   ```

   `WpBootstrap::configure()` (WP-011) registers it as `Middag\Framework\Http\Contract\ExceptionRendererInterface`, with its `WpDebug` built by the runtime factory `WpDebug::fromConstants()`, so `WP_DEBUG_DISPLAY` and `display_errors` are read in the request and never compiled into the dump; the renderer shows detail when `$debug->displayEnabled` (rule 14). The constructor calls the parent with `debug: null`, so the parent never adds a debug payload or a log line; the adapter adds the debug detail itself (rules 3 and 15).
2. The renderer picks the body by the entry, from the `$isJson` flag that `ExceptionRenderListener` computes (FW-010) and the WordPress request type:
   - `$isJson` true (every REST request reaches the renderer with `$isJson` true, WP-007; Ajax and JSON clients): the framework envelope `{"success": false, "error": <code>, "message": <text>}`, status and headers from the throwable, produced by the parent.
   - a browser request in the admin (`is_admin()`, `wp-includes/load.php:1356`, and not `wp_doing_ajax()`): a fragment, `<div class="notice notice-error"><p>…</p></div>`, the markup `wp_admin_notice()` prints (`wp-includes/functions.php:9137`), so the error sits inside the admin chrome that the page callback has already started. The renderer builds the markup itself and never calls `wp_admin_notice()`, which echoes.
   - any other browser request (front page routes): a minimal document in the style of `wp_die()` (`<body id="error-page">`, `wp-includes/functions.php:4034`), produced by `renderHtmlPage()`.
   - a status of 401 on a browser request outside the admin: a `302` to `wp_login_url($redirectTo)` (`wp-includes/general-template.php:446`), where `$redirectTo` is the path and query the browser requested (`getRequestUri()`, which a routed request keeps as the physical URL, WP-007), never a header value, so a site in a subdirectory or a page with a query comes back to itself. A 401 on `$isJson` stays the envelope.
3. The message in every body is the `$message` the listener passes (FW-010 decides what it carries for 4xx and 5xx). It is escaped with `htmlspecialchars(…, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')` in HTML and encoded by `JsonResponse` in JSON. When `$debug->displayEnabled` is true and the status is 500 or more, the renderer adds the detail: the `debug` member of the JSON envelope (`message`, `exception`, `file` as `path:line`, `trace`), or an escaped `<pre>` block under the HTML message. A 4xx never carries detail. The trace is always `TraceFormatter::format()` (rule 15).
4. The renderer returns a `Response` and nothing else. It never calls `wp_die()`, `die`, `exit`, `status_header()`, `header()` or `echo`, and it writes no log line. Every error response carries `Cache-Control: no-store`.

### Logging

5. The container's `Psr\Log\LoggerInterface` is `Middag\Framework\Logging\FailSafeLogger(Middag\Framework\Logging\RedactingLogger($inner, $redactor))` (FW-010, FW-025), registered by `WpBootstrap::configure()`. `$inner` is the service `middag.wordpress.logger.inner`, a `WpErrorLogLogger` by default. A consumer replaces that one id with another PSR-3 logger (for example a WooCommerce logger); the two decorators are not replaceable, and `LoggerInterface` is tagged `middag.host_entry` (FW-022). No adapter class builds a logger, reads a file path or a channel from a host global, or defaults a `LoggerInterface` argument: every adapter class that logs takes `Psr\Log\LoggerInterface` by constructor, with no null and no default. The one exception is the kernel before its container exists: `WpKernel` (the boot, the version guard of boot step 2, the container dump and the uninstall entry, whose boot may fail) and the `WpLibraryVersionNotice` it runs with write through the framework's `ErrorLogFallbackLogger`, because there is no container logger yet. Inside the container, the version guard takes the container's `LoggerInterface` too.
6. `Middag\WordPress\Logging\WpErrorLogLogger` (`final class WpErrorLogLogger extends Psr\Log\AbstractLogger`, `@api`):

   ```php
   public function __construct(
       string $channel,
       Middag\Framework\Logging\Contract\ActorResolverInterface $actor,
       Middag\Framework\Logging\Contract\OriginResolverInterface $origin,
       bool $debug = false,
   );

   public function log(mixed $level, string|\Stringable $message, array $context = []): void;
   ```

   - It writes one line per record through `error_log($line)` with message type 0, so the line goes wherever the site's PHP error log goes (`wp-content/debug.log` with `WP_DEBUG_LOG`). It creates no file, raises no PHP error and echoes nothing.
   - The line is `[<channel>] <LEVEL> <message> | actor=<actor> origin=<origin> | <context as JSON>`. `{name}` placeholders are interpolated from scalar and `Stringable` context values (PSR-3). Control characters and line breaks in the message, the actor, the origin and every context string are escaped (`\n`, `\r`, `\xNN`), so a request value cannot forge a second log line. The context is encoded with `JSON_PARTIAL_OUTPUT_ON_ERROR`; an object that is not `Stringable` is written as its class name.
   - The `exception` context entry (the key `ErrorListener` uses, `ErrorListener.php:177` on 7.4, `:171` on 8.1) is written as `<class>: <message> at <file>:<line>` followed by `TraceFormatter::format()`, previous exceptions included.
   - The threshold is `debug` when `$debug` is true and `warning` otherwise. An unknown level throws `Psr\Log\InvalidArgumentException`.
   - The channel is `HostComponentContextInterface::componentName()` (the consumer's injected context, FW-015), so two plugins in one request write two channels.
7. `Middag\Framework\Logging\Contract\SecretRedactorInterface` is `DefaultSecretRedactor` with the WordPress fragments added: `new DefaultSecretRedactor(['nonce', 'cookie', 'session', 'wordpress_logged_in', 'wordpress_sec', 'salt', 'logged_in_key', 'user_pass', 'pass1', 'pass2', 'activation_key', 'rp_key', 'postpass'])`, registered by `WpBootstrap::configure()`. `_wpnonce`, `X-WP-Nonce`, `Cookie`, `Set-Cookie`, session tokens and the WordPress salts are therefore redacted in any record, nested arrays included. The fragments also cover the WordPress keys of passwords and reset tokens: `logged_in_key`, `user_pass`, `pass1`, `pass2`, `activation_key`, `rp_key` and `postpass`. The authentication cookie of a site without SSL, `wordpress_<COOKIEHASH>`, has no fragment of its own (a fragment `wordpress_` would be too wide); `Logging\WpSecretRedactor` (`@internal`), the container's `SecretRedactorInterface`, applies the framework's redactor and then redacts a key of exactly that shape, `wordpress_` and 32 hex characters, nested arrays included. A site that defines its own `COOKIEHASH` of another shape is not covered by that rule: its authentication cookie keeps the fragment-free name `wordpress_<COOKIEHASH>`, so such a site replaces the inner logger or redacts that name upstream. The framework's `RedactingLogger` hands every `key=value` pair of the message to the same redactor.

### Actor and origin

8. `Middag\WordPress\Logging\WpActorResolver` (`final readonly class`, `@api`, implements `ActorResolverInterface`): `public function __construct(HostComponentContextInterface $component)` and `public function resolve(): string`. The value is `system` while a task of the component runs (`current_action()` starts with `<component>_messenger_` or `<component>_recurring_`, WP-010), `user:<ID>` when `get_current_user_id()` (`wp-includes/user.php:726`) is above zero, `system` under WP-Cron or WP-CLI without a user, and `anonymous` otherwise. It never carries a login name, an email address or a display name.
9. `Middag\WordPress\Logging\WpOriginResolver` (`final readonly class`, `@api`, implements `OriginResolverInterface`): `public function __construct(HostComponentContextInterface $component)` and `public function resolve(): string`. The value is the first match of: `cli` (`WP_CLI` true), `task` (the task prefixes of rule 8), `rest` (`REST_REQUEST` defined), `ajax` (`wp_doing_ajax()`), `cron` (`wp_doing_cron()`), `admin` (`is_admin()`), `web`.
10. `WpBootstrap::configure()` registers both under `ActorResolverInterface` and `OriginResolverInterface`. Each container holds its own pair, built over its own component, and neither reads a library static.

### One log line per failure

11. A failure inside the kernel is logged once, by `ErrorListener`, bound to the container `LoggerInterface` by `HttpKernelFactory::register()` (FW-001, FW-010). The level is Symfony's order (FW-010): a `middag.exceptions_mapping` entry, `#[WithLogLevel]`, then `critical` or `error`. The adapter adds no mapping entry: its exceptions extend `MiddagInfrastructureException` (a 500 at `error`) and a `WP_Error` is not a throwable. The renderer and the emitter write no log line.
12. A host callback outside the kernel that catches a `Throwable` logs it once through the container logger with `['exception' => $throwable]` as context, then either fails closed or propagates. It never turns a throwable into a string and never swallows it unlogged. A logger that throws never changes the outcome (`FailSafeLogger`).

### Debug

13. `Middag\WordPress\Runtime\WpDebug` (`final readonly class`, `@api`) is the one debug decision.

    ```php
    public function __construct(public bool $enabled, public bool $displayEnabled);
    public static function fromConstants(): self;
    ```

    `enabled` is true only when `WP_DEBUG` is defined and `=== true`. `displayEnabled` is true only when `enabled` is true and either `WP_DEBUG_DISPLAY === true`, or it is `null` and `ini_get('display_errors')` is truthy. `WP_DEBUG_DISPLAY` alone never turns anything on, and `wp_get_environment_type()` is never read for debug (FW-010: the environment is not a debug switch).
14. `WpDebug` is the single source of the debug decision for the whole library: `WpBootstrap::getOptions()['debug']` is `WpDebug::fromConstants()->enabled`, and `WpBootstrap::configure()` sets the container parameter `kernel.debug` from that same value (`WpDebug::enabled`) and no other class reads `WP_DEBUG`. `kernel.debug` is read by `HttpKernelFactory::register()` and `ErrorListener`. `configure()` also builds `WpErrorLogLogger` with `debug: WpDebug::enabled`, and `WpExceptionRenderer` over the runtime `WpDebug`, whose `displayEnabled` is not part of the dump. A site with `WP_DEBUG` true and `WP_DEBUG_DISPLAY` false (the usual "debug to the log" setup) logs at debug level and shows no detail in a response. `kernel.debug` therefore governs the log level only: `Runtime\WpDebugDisplayPass` (`@internal`) gives the three framework listeners that decide what a response shows, the debug mark that `ApiResponses::errorResponse()` reads (`middag.listener.debug_mark`), the exception render listener that hands the raw 5xx message to the renderer (`middag.listener.exception_render`) and Symfony's `router_listener`, the display decision instead of `%kernel.debug%`, as a runtime factory that is not compiled into the dump.

### Trace without argument values

15. `Middag\WordPress\Logging\TraceFormatter` (`final class`, `@internal`) has one method, `public static function format(\Throwable $throwable, int $maxFrames = 30): string`. It walks `getTrace()`, writes `#<n> <file>(<line>): <Class><type><function>()` per frame, never reads a frame's `args`, stops after `$maxFrames` with a `… <k> more frames` line, and repeats the same layout for every `getPrevious()` under `Caused by <class>: <message>`. It is the only trace writer of the adapter, for the logger and for the renderer, and it does not depend on `zend.exception_ignore_args`.

### Fatal errors

16. **Fatal errors.** Only the serving plugin registers the framework's `FatalErrorHandler` and `ShutdownCleanup`, once per process, from the entry that handles the main request: the REST callback, the admin page entry on `admin_init` or the front entry (WP-007 rule 3; the flag is `WpKernel::$shutdownGuard`, WP-011). A plugin that is not the serving one never registers them, and the shell callback that only emits a kept render does not register them again. WordPress's own handler (`wp-settings.php:69`) is registered first and owns recovery mode: when it is enabled (`wp_is_fatal_error_handler_enabled()`) the framework handler only writes its log line with the correlation id and prints nothing, so one body leaves; when it is disabled the framework handler writes the envelope of FW-010 if headers are not sent. A throwable from code outside the kernel (a hook callback, a task) follows rule 12. The guard logs the first line of the fatal message only: the `Stack trace:` PHP appends to an uncaught throwable, which carries argument values when `zend.exception_ignore_args` is off, is cut before the record. The guard is `Middag\WordPress\Runtime\FatalErrorGuard` (`@internal`), a `kernel.request` listener of every plugin's kernel that acts on the main request only and claims `WpKernel::claimShutdownGuard()`; it reports through the framework's `FatalErrorHandler`, built at shutdown with `WpDebug::fromConstants()->displayEnabled`, and writes the body through the SAPI port with `Cache-Control: no-store`. The request metadata is the server bag of the main request it was registered on.

## Symfony reference

Versions: the 7.4 trees and the `vendor-check/v81` trees (the framework checkout's own v8.1.5 tree has other line numbers and is not cited). `symfony/http-kernel` 7.4.25 and 8.1.13; `symfony/messenger` 7.4.24 and 8.1.12; `monolog/monolog` 3.10.0; `psr/log` 3.0.2. Paths are relative to the package.

| Behaviour used | Package path | 7.4 | 8.1 |
|---|---|---|---|
| `ErrorListener` arguments: controller, logger, debug, mapping | http-kernel `EventListener/ErrorListener.php` | `:39-46` | `:39-46` |
| One log call per failure, message `Uncaught PHP Exception …` | `ErrorListener.php` `logKernelException()` | `:48`, `:74` | `:48`, `:74` |
| The exception travels in the context under `exception` | `ErrorListener.php` `logException()` | `:167`, `:177` | `:162`, `:171` |
| Level order: mapping, `#[WithLogLevel]`, default | `ErrorListener.php` `resolveLogLevel()` | `:183` | `:177` |
| A `null` controller makes `onKernelException()` a no-op | `ErrorListener.php` | `:77-81` | `:77-81` |
| Subscribed events and priorities | `ErrorListener.php` `getSubscribedEvents()` | `:150` | `:150` |
| `getTraceAsString()` as the stack trace writer (the rejected path) | monolog `Formatter/LineFormatter.php` `stacktracesParser()` | `:290-292` (3.10.0) | same |

Laravel has no counterpart for the actor and origin resolvers; the Monolog processor of the framework (`ActorOriginProcessor`) stamps `extra.actor` and `extra.origin`, and this adapter writes the same two fields into its own line format.

WordPress host references (WordPress 6.9.4, paths relative to the WordPress root; Action Scheduler is not involved in this record):

| Fact | Reference |
|---|---|
| `WP_DEBUG` read by `wp_debug_mode()`; `error_reporting( E_ALL )` | `wp-includes/load.php:613-614` |
| `WP_DEBUG_DISPLAY` true sets `display_errors` 1; `null` leaves the global setting | `wp-includes/load.php:616-619` |
| `WP_DEBUG_LOG` points `error_log` at `debug.log` and turns `log_errors` on | `wp-includes/load.php:622-632` |
| Non-debug error reporting level | `wp-includes/load.php:635` |
| `display_errors` forced off for REST, Ajax, JSON, XML-RPC | `wp-includes/load.php:642-647` |
| `WP_DEBUG` default and `WP_DEBUG_DISPLAY` default | `wp-includes/default-constants.php:94-96`, `:104-105` |
| `wp_get_environment_type()` | `wp-includes/load.php:250` |
| `wp_doing_ajax()`, `wp_doing_cron()`, `wp_is_json_request()`, `is_admin()` | `wp-includes/load.php:1745`, `:1781`, `:1915`, `:1356` |
| `REST_REQUEST` defined when a REST request is served | `wp-includes/rest-api.php:457` |
| `wp_die()` and its handler selection; the default handler | `wp-includes/functions.php:3769`, `:3787-3830`, `:3855` |
| `wp_die()` default document markup | `wp-includes/functions.php:4034` |
| `wp_admin_notice()` | `wp-includes/functions.php:9137` |
| `wp_trigger_error()` | `wp-includes/functions.php:6091` |
| `wp_register_fatal_error_handler()` called at load; `WP_Fatal_Error_Handler::handle()` | `wp-settings.php:69`; `wp-includes/error-protection.php:81`; `wp-includes/class-wp-fatal-error-handler.php:20`, `:31` |
| `get_current_user_id()`, `wp_get_current_user()` | `wp-includes/user.php:726`; `wp-includes/pluggable.php:69` |
| `wp_login_url()` | `wp-includes/general-template.php:446` |
| `doing_action()` | `wp-includes/plugin.php:671` |
| `esc_html()` | `wp-includes/formatting.php:4689` |

## Deliberate exceptions

| Exception | Reason |
|---|---|
| An own `WpErrorLogLogger` instead of Monolog with `ErrorLogHandler` and `ActorOriginProcessor` | Monolog's `LineFormatter` writes the trace with `getTraceAsString()` (`:292`), which prints frame arguments unless the PHP ini hides them, and the adapter cannot rely on that ini. The own line also escapes line breaks, so a request value cannot forge a record. The actor and origin fields are the same two the framework processor writes. |
| The logger writes through `error_log()`, never `trigger_error()` or `wp_trigger_error()` | `trigger_error()` can echo a record, with its trace, into the page (`wp_trigger_error`, `functions.php:6091`). `error_log()` goes only to the configured log. |
| No log file and no `LoggerFactory` branch | A rotating file under `wp-content` is reachable by URL on many servers. The PHP error log is the destination WordPress itself configures (`load.php:622-632`). |
| `debug` is `WP_DEBUG === true`, stricter than WordPress | WordPress tests `if ( WP_DEBUG )` (`load.php:613`), so the string `'false'` turns it on. Here only the boolean `true` counts, as FW-010 requires ("only `true` counts"), and a misdefined constant fails closed. |
| `displayEnabled` also needs `WP_DEBUG_DISPLAY` not false | A site that hides PHP errors from the page also hides ours. The log keeps debug level whenever `WP_DEBUG` is true. |
| On REST, Ajax and JSON requests the 5xx detail follows `WP_DEBUG_DISPLAY === true` although WordPress forces `display_errors` off there (`load.php:642-647`) | `displayEnabled` is one decision per request, read from the constants. A site with `WP_DEBUG_DISPLAY` true is a development site that asked to see errors; its JSON 5xx carries the `debug` member. With `WP_DEBUG_DISPLAY` null or false nothing is shown on any surface. |
| A plugin that decorates `LoggerInterface` (`decorates:`) is outside the fixed chain | The chain pass moves a plugin's own definition or alias of `LoggerInterface` to the inner id. A decorator is applied later, by Symfony's `DecoratorServicePass`, and wraps the chain from outside, so it receives a record before the redaction. Replace `middag.wordpress.logger.inner` instead. |
| `WpExceptionRenderer` extends `DefaultExceptionRenderer` and builds the debug detail itself | The parent's debug payload uses `getTraceAsString()`. Constructing the parent with debug off and adding the detail with `TraceFormatter` keeps argument values out of every response. |
| The renderer returns a `wp_die()`-style document instead of calling `wp_die()` | `wp_die()` prints and exits (`functions.php:3855`), which would skip the kernel's emitter, the `terminate()` step and the `Cache-Control` rule. |
| `Cache-Control: no-store` on every error response | WordPress sends no cache header on a `wp_die()` page, and a page cache or a CDN would keep a 4xx or 5xx body. |
| The actor is an id, never a login or an email | A log line is read by operators and shipped to third parties; the id is enough to find the user. |
| The framework `FatalErrorHandler` prints nothing while WordPress's fatal error handler is enabled | WordPress registers its own at `wp-settings.php:69` and owns recovery mode; two handlers that print would send two bodies. The framework handler still logs the fatal with its correlation id. |
| The adapter adds no `middag.exceptions_mapping` entry | Moodle maps its own throwables (`required_capability_exception`); WordPress has no throwable for access, and `WP_Error` is a value. |

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| Rule 1: the renderer is the `ExceptionRendererInterface` of the container, with a runtime `WpDebug` whose `displayEnabled` is not in the dump, and the parent holds debug off | `tests/Http/WpExceptionRendererTest::isBoundAsTheFrameworkRenderer` | coded |
| Rule 2: JSON envelope for `$isJson`, a REST failure included, and a failure outside the kernel answers the same envelope | `tests/Http/WpExceptionRendererTest::jsonUsesTheEnvelope`, `tests/Integration/Http/RestEntryIntegrationTest::aRestFailureReachesTheRendererAsJson`, `tests/Http/WpRestErrorEnvelopeTest::aFailureOutsideTheKernelIsTheRendererEnvelope` | coded |
| Rule 2: admin notice fragment, front document, 401 login redirect to the URL the browser requested, never a header | `tests/Http/WpExceptionRendererTest::adminGetsANoticeFragment`, `::frontGetsAnErrorPageDocument`, `::unauthorizedOnTheFrontRedirectsToLogin`, `::loginRedirectIgnoresHeaders`, ::theLoginReturnsToTheUrlTheBrowserRequestedNotTheRoutePath | coded |
| Rule 3: the message is escaped in HTML and 5xx detail appears only with `displayEnabled`; a 4xx never has detail | `tests/Http/WpExceptionRendererTest::escapesTheMessage`, `::detailOnlyForServerErrorsWithShowDetail` | coded |
| Rule 4: the renderer never exits, echoes, sends headers or logs, and every error response is `no-store` | `tests/Http/WpExceptionRendererTest::returnsAResponseOnly`, `::errorResponsesAreNoStore`, `tests/Architecture/NoDieInRendererTest::rendererCallsNoExit` | coded |
| Rule 5: the container logger is `FailSafeLogger(RedactingLogger(inner))`, the inner id is replaceable and the decorators are not (a plugin's own `LoggerInterface`, definition or alias, becomes the inner logger), `LoggerInterface` is a host entry, no adapter class defaults a logger, and only the kernel before its container builds one | `tests/Runtime/WpLoggerChainTest::chainIsFixed`, `::innerIdIsReplaceable`, `::aPluginThatBindsLoggerInterfaceReplacesOnlyTheInnerLogger`, `::aPluginAliasForLoggerInterfaceReplacesOnlyTheInnerLogger`, `tests/Runtime/WpBootstrapTest::theLibraryHostEntriesAreTaggedOnce`, `tests/Architecture/LoggerInjectionTest::noAdapterClassDefaultsALogger`, `::onlyTheKernelBeforeItsContainerBuildsALogger` | coded |
| Rule 6: one line through `error_log()`, format, placeholder interpolation, escaped line breaks, threshold by `debug`, unknown level throws, the channel is the component name | `tests/Logging/WpErrorLogLoggerTest::writesOneLine`, `::escapesLineBreaks`, `::interpolatesPlaceholders`, `::thresholdFollowsDebug`, `::unknownLevelThrows`, `::channelIsTheComponent` | coded |
| Rule 6: the `exception` entry is written as class, message, file:line and a trace with no argument values | `tests/Logging/WpErrorLogLoggerTest::exceptionEntryHasNoArguments` | coded |
| Rule 6: no file is created and no PHP error is raised | `tests/Logging/WpErrorLogLoggerTest::createsNoFileAndRaisesNoError` | coded |
| Rule 7: a record with `_wpnonce`, `X-WP-Nonce`, `Cookie`, a session token and `password` reaches the inner logger redacted | `tests/Logging/WpSecretRedactionTest::wordpressKeysAreRedacted`, `::aSecretInTheMessageIsRedactedToo`, `::theAuthCookieIsRedactedWhenNested` | coded |
| Rules 8 and 9: actor and origin values for each entry kind | `tests/Logging/WpActorResolverTest::valuesByEntry`, `tests/Logging/WpOriginResolverTest::valuesByEntry` | coded |
| Rule 8: the actor never carries a login name or an email address | `tests/Logging/WpActorResolverTest::neverCarriesAName` | coded |
| Rule 10: two containers in one request hold their own resolvers, logger and renderer; no cross-read | `tests/Runtime/TwoPluginsLoggingIsolationTest::eachContainerHasItsOwnLoggingParts` | coded |
| Rule 11: a 5xx through the kernel is logged exactly once, by `ErrorListener`, at the Symfony level order; the adapter adds no mapping entry | `tests/Http/ErrorListenerLoggingTest::oneLineOneLevel`, `::anAdapterExceptionIsLoggedOnceToo`, `tests/Runtime/WpBootstrapTest::addsNoExceptionsMapping` | coded |
| Rule 11: a failing logger does not change the response | `tests/Http/ErrorListenerLoggingTest::aFailingLoggerDoesNotChangeTheResponse` | coded |
| Rule 12: a callback outside the kernel logs the exception object once and never swallows unlogged | `tests/Cron/CronRegistrarGuardTest::exceptionIsLoggedOnceWithTheObject` | coded |
| Rule 12: a REST authorization that throws (an access requirement that cannot be resolved) is logged once with the exception object and denied, and a throwing logger still denies | `tests/Http/WpRestKernelAuthorizeFailClosedTest::authorizeDeniesAndLogsWhenResolvingTheRequirementThrows`, `::authorizeStillDeniesWhenTheLoggerThrows` | coded |
| Rule 13: `enabled` only for boolean `true`; `displayEnabled` for `true`, for `null` with `display_errors` on, and never from `WP_DEBUG_DISPLAY` alone | `tests/Runtime/WpDebugTest::enabledOnlyForBooleanTrue`, `::displayAloneNeverEnables`, `::nullDisplayFollowsTheIni`, `::fromConstantsReadsWpDebugOnly` (separate process) | coded |
| Rule 13: the environment type is never read for debug | `tests/Runtime/WpDebugTest::environmentTypeIsNotADebugSwitch` | coded |
| Rule 14: `kernel.debug`, the logger threshold and the renderer detail come from `WpDebug`; `WP_DEBUG` true with display off logs at debug and shows no detail | `tests/Runtime/WpBootstrapTest::debugParametersFollowWpDebug`, `::debugToTheLogLogsAtDebug` (separate process), `::getOptionsDebugIsWpDebugEnabled`, `tests/Http/ErrorBodyDebugTest::debugToTheLogShowsNoDetailInAnyResponse`, `::aControllerDebugPayloadLeavesOnlyWithTheDisplayOn` (separate processes), `tests/Runtime/WpDebugDisplayPassTest::theThreeResponseListenersTakeTheRuntimeDisplay`, `::theDumpCallsTheFactoryInsteadOfAValue`, `tests/Runtime/WpDebugTest::noOtherClassReadsWpDebugConstant`, `tests/Http/WpExceptionRendererTest::noDetailWhenDisplayIsOff` | coded |
| Rule 15: no argument value in the trace, with `zend.exception_ignore_args` off; previous exceptions; the frame cap | `tests/Logging/TraceFormatterTest::neverPrintsArguments`, `::followsPrevious`, `::capsFrames` | coded |
| Rule 16: only the serving plugin registers `FatalErrorHandler` and `ShutdownCleanup`, once per process; with WordPress's handler enabled the framework handler prints nothing; changing `WP_DEBUG_DISPLAY` changes the detail with no recompile | `tests/Runtime/FatalErrorGuardTest::twoPluginsRegisterOneShutdownGuard`, `::aPluginThatIsNotTheServingOneDoesNotRegisterIt`, `::wordPressOwnsTheBodyWhenItsHandlerIsEnabled`, `::nothingIsWrittenOnceHeadersAreSentOrForANonFatalError`, `::theStackTraceOfAnUncaughtFatalIsNotLogged`, `::theDetailFollowsTheDisplayReadAtShutdown` (separate process), `tests/Http/WpExceptionRendererTest::displayIsReadAtRunTime` | coded |

## Consumer impact

**WordPress plugins**
- Get logging, rendering, redaction and the two resolvers from `WpBootstrap::configure()`, which the base kernel calls in the build (WP-011). A plugin that wants another sink binds only `middag.wordpress.logger.inner`; the redaction and fail-safe decorators stay.
- Pass `LoggerInterface` to every class that logs. Classes that default a logger (the mail sender and template, the hookfile loader) take it by constructor, and `LogSupport` and its `LoggerFactory` branch do not exist.
- Read server errors from the site's PHP error log, one line per failure with `actor` and `origin`, and find a task failure by `origin=task`.
- A plugin with `WP_DEBUG` true and `WP_DEBUG_DISPLAY` false gets debug-level lines and a response without detail; with both on it also gets the `debug` member in the JSON envelope and a `<pre>` block in HTML, with no argument values.
- Register no fatal handler of their own: the adapter registers the framework's for the serving plugin, and WordPress's recovery mode keeps the body.

**WordPress boilerplate**
- Ships a plugin kernel and a `WP_DEBUG`-aware example of a failing controller whose 4xx and 5xx bodies show on admin, front and REST.
- Shows `#[WithLogLevel]` on a custom exception and `middag.exceptions_mapping` for a foreign exception.

**Demo, WordPress shell**
- The shared `domain/` throws `MiddagNotFoundException`, `MiddagValidationException` and `MiddagAuthorizationException`; the WordPress shell answers all three through `WpExceptionRenderer` with the same `error` codes as the standalone and Moodle shells (FW-010).
- The shell asserts that a 5xx leaves exactly one line in the PHP error log and that the line holds no nonce, cookie or password.

## Amendments

- **2026-12-28.** The logger chain is `FailSafeLogger(RedactingLogger(TraceLogger(inner)))` (rule 5). `TraceLogger` of the framework (FW-010) adds `_trace` to each record: the id of the request, the version of the plugin, the environment and the event. `WpBootstrap::configure()` sets `middag.version` and `middag.environment`; both are part of the key of the container dump, so neither is stale in it. A plugin replaces the inner logger, never the three decorators. Test: `tests/Runtime/WpLoggerChainTest`.
- **2026-12-28.** What runs before the container, or without one (a boot that failed, the activation, the uninstall, the version guard), logs through `Logging\LoggerWithoutContainer`: `FailSafeLogger(RedactingLogger(ErrorLogFallbackLogger))` with the fragments of rule 7. Before, those lines were written as they came. It is the only class of `src/` that builds a logger (`tests/Architecture/LoggerInjectionTest`). Test: `tests/Logging/LoggerWithoutContainerTest`.
- **2026-12-28.** Every error of the plugin says the id of the request in the header and in the body: `WpExceptionRenderer` writes it in the JSON envelope (`request`) and under the message of the page, `WpErrorRequestIdListener` in the envelope that a controller answers, and `WpRestKernel` in what WordPress answers on a path of the kernel (`data.request`). An error of another plugin is left as it is. Test: `tests/Integration/Http/RestCorsOverHttpTest`.
- **2026-12-28.** An unexpected error is told once to the bound `ErrorReporterInterface`, by the framework's `ErrorReports`: a request answered with 500 or more when the kernel terminates, on `shutdown` for a REST route, and a queued work that is not tried again. The adapter adds the two paths that have no event of a worker or of a request: the console of rule 19 of WP-010, whose application now has the dispatcher of the plugin, and the tick of a recurring command. The build that compiles asks `ErrorReports` to say in the log that the tool has no destination. Tests: `RestCorsOverHttpTest::onlyAnUnexpectedErrorIsReportedAndOnce`, `MessengerConsoleTest::aWorkThatFailedForGoodIsReportedAndAWrongCallIsNot`, `MessengerConsoleExitCodeTest::anErrorOfACommandReachesTheListenersOfThePluginAndAWrongCallDoesNot`, `WpRecurringSchedulerTest::tickLogsAndNeverRethrows`.
- **2026-12-31.** Rule 1: `Http\WpExceptionRenderer` is `@internal`, and no longer `@api`. A plugin asks for the framework's `ExceptionRendererInterface`. Its behaviour does not change. The closed list is `API-STABILITY.md` (WP-006, amendment of 2026-12-31).
- **2026-12-31.** Rule 5: a plugin logger that is synthetic, or an alias of one, stops the start with a message that says to register a class or a factory. Test: `tests/Runtime/WpLoggerChainTest::aLoggerGivenReadyStopsTheStartAndTheErrorSaysWhatToDo`.
