---
title: 'The WordPress entry speaks HttpFoundation, one kernel per plugin, and emits through a host emitter'
status: accepted
date: 2026-12-04
last-updated: 2026-12-06
lang: en
domains: [wordpress, http, security]
deciders: [leadership]
decision: 'Each WordPress plugin enters through its own kernel class (WP-011); one WpRequestFactory builds the HttpFoundation Request (superglobals through wp_unslash, REST from the separate bags of WP_REST_Request, origin from home_url() or site_url()); the plugin''s framework kernel handles it as the main request only when the plugin serves the request, and as a sub-request otherwise; WpResponseEmitter emits the Response through sendContent() with the header replace policy as the one documented exception; no PSR-7 type is left in a public signature; debug comes only from WP_DEBUG.'
related: ["middag-php-framework:FW-001", "middag-php-framework:FW-010", "middag-php-framework:FW-012", "middag-php-framework:FW-015", "middag-php-framework:FW-016", "middag-php-framework:FW-019", "middag-php-framework:FW-020", "middag-php-framework:FW-021", "middag-php-framework:FW-022", "middag-php-framework:FW-024", "middag-php-moodle:MDL-023", "middag-php-moodle:MDL-026", WP-001, WP-004, WP-008, WP-009, WP-011]
enforced_by:
  mdgstan: []
  docs: []
---

# WP-007: The WordPress entry speaks HttpFoundation, one kernel per plugin, and emits through a host emitter

## Context

A WordPress plugin is not the owner of its request. Several plugins share one PHP process, WordPress has already unslashed or slashed the superglobals in its own way, queued headers of its own and decided who is logged in, and it ends the request itself. Five facts about the adapter as it stands, each with its source, set the problem.

- **Two builders of the request, and raw superglobal reads in five more places.** `Request::createFromGlobals()` is called in `src/Admin/AdminRouteRegistrar.php:377` and in `src/Http/Routing/WpRouter.php:60`. `$_GET`, `$_SERVER`, `$_REQUEST` and `$_POST` are read directly in `src/Admin/AdminRouteRegistrar.php:179`, `:183`, `:260`, `:266`, `:267`, in `src/Http/WpHttpKernel.php:126`, in `src/Http/Security/CsrfGuard.php:145` and `:148`, and in `src/Http/Inertia/InertiaAdapter.php:92` and `:99`.
- **Nothing unslashes.** WordPress adds slashes to `$_GET`, `$_POST`, `$_COOKIE` and `$_SERVER` in `wp_magic_quotes()` (`wp-includes/load.php:1285-1293`), and `wp-settings.php:599` runs it after `plugins_loaded` (`wp-settings.php:593`). No file under `src/` calls `wp_unslash()`, so a value such as `O'Brien` reaches a controller as `O\'Brien`. The REST server unslashes by itself (`wp-includes/rest-api/class-wp-rest-server.php:376-380`).
- **The REST action reads a merged view.** `WpRestKernel::resolveArguments()` calls `$request->get_param()` (`src/Http/WpRestKernel.php:449`). `get_param()` searches JSON, then the body, then the query string, then the URL captures (`wp-includes/rest-api/class-wp-rest-request.php:361-384`), so `?id=7` shadows the `id` capture of `/orders/(?P<id>\d+)`. The REST kernel has its own argument resolution (`src/Http/WpRestKernel.php:436-461`) and its own middleware chain (`:203-268`).
- **PSR-7 and a buffered body.** The admin path converts a Symfony request to PSR-7 and back (`src/Admin/AdminRouteRegistrar.php:389-391`), and emits `(string) $response->getBody()` (`:407`). `WpHttpKernel` extends the framework PSR-15 kernel, whose `handle(ServerRequestInterface $request): ResponseInterface` is the public entry of the framework release that this package requires (`src/Http/Contract/HttpKernelInterface.php:38` in `middag-io/framework` 2.0.0-rc.4). A PSR-7 response cannot stream. The emitter interface has five methods and `write(string $body)` echoes a string (`src/Http/Contract/ResponseEmitterInterface.php:28-58`, `src/Http/PhpSapiEmitter.php:83-86`).
- **A kernel API that reads "the" kernel.** `Runtime\Kernel` is an abstract class with a static API: `init()`, `container()`, `get()`, `swap()`, `handle()`, `dispatch()`, `routing()` and `shutdown()` (`src/Runtime/Kernel.php:88-222`). The storage is a static property that each plugin writes in its own subclass (`:235`). Code in the library that calls `Kernel::get()` cannot say which plugin's kernel it reads, and the README tells every plugin to call `YourKernel::init()` (`README.md:72`). No debug decision exists anywhere in `src/`: a search for `WP_DEBUG` finds nothing.

The framework fixes the shape of the answer. Hosts enter at HttpFoundation and emit through a host emitter (`middag-php-framework:FW-001`). The consumer owns the composition root, and a WordPress plugin injects its own `HostComponentContextInterface` and never reads the `HostContext` slot (`middag-php-framework:FW-015`). WordPress runs one kernel per plugin and each plugin declares its facade slot (`middag-php-framework:FW-016`, `middag-php-framework:FW-022`). The Moodle adapter fixes the same entry with Moodle's constraints (`middag-php-moodle:MDL-023`, `middag-php-moodle:MDL-026`). WordPress differs on four points: several plugins share a process, there is no PHP session, REST arrives as a `WP_REST_Request` after WordPress authenticated the caller, and the nonce is the only token.

Rejected alternatives:

| Alternative | Why not |
|---|---|
| Keep the library's static `Kernel` API with one subclass slot per plugin | A library class cannot tell whose container `Kernel::get()` returns. The static entries are kept only on each plugin's own class, keyed by `static::class` (`WP-011`). |
| Convert every `Response` to PSR-7 and let WordPress echo it | PSR-7 cannot stream, and the conversion buffers `StreamedResponse` and `BinaryFileResponse` (`psr-http-message-bridge` `PsrHttpFactory::createResponse()`, `:153`). |
| Build the REST `Request` from `$_GET`, `$_POST` and `php://input` as the admin path does | WordPress has already parsed, unslashed and routed the request. A second parse can disagree with the first (the route captures, the JSON content type, the method) and cannot see a request that WordPress synthesised, such as one of `/batch/v1` (`class-wp-rest-server.php:1731-1739`). |
| Convert with `get_param()` | The merged view lets the query string shadow a route capture. The bags stay separate. |

## Decision

### The plugin kernel and its entries

1. **The kernel is WP-011's.** Each plugin declares `final class Kernel extends WpKernel`; the base kernel owns the boot, the build order, the dump and the failure boundary (`middag-php-wordpress:WP-011`). The plugin's `wire()` registers its entries through `on()`, each closure reading its services through `static::get()`. Nothing in the library reads "the" kernel.

2. **Entry lines.**

   | Line | Hook | Runs | Builds a `Request` |
   |---|---|---|---|
   | boot | `plugins_loaded` (`wp-settings.php:593`) | `Kernel::init()` (WP-011) | no |
   | front routes | `init`, priority 5 | `PublicRouteRegistrar::register()` adds the rewrite rules and the query variable; it hooks nothing on `template_redirect` | no |
   | REST | `rest_api_init` (`wp-includes/rest-api.php:636`) | `RestRouteRegistrar::register()` and `RestRouteAttributeRegistrar::register()`, which call `register_rest_route()` through `WpRestKernel::registerRoute()` only | at dispatch, `WpRestKernel` |
   | admin menu | `admin_menu` | `AdminRouteRegistrar::register()` adds the menu pages | no |
   | admin page request | `admin_init` (`wp-admin/admin.php:180`) | `Kernel::handle()`, which calls `AdminRouteRegistrar::handleEarlyRequest()` for every request of the plugin's page, safe or not. It acts only when `$pagenow` is `admin.php` and `page` is a slug this plugin registered (WP-008 rule 23); in `admin-post.php`, `admin-ajax.php` and every other admin script it does nothing. One gate decision on the page's and the action's requirements comes first; a safe request that matches no route runs the plugin's `AdminPageFallbackInterface` (WP-008 rule 23) | yes, `WpRequestFactory` |
   | admin page render | the `add_menu_page()` callback | `AdminRouteRegistrar::renderApp()` emits the body that `handleEarlyRequest()` kept; status, headers and cookies already left on `admin_init`; it calls no kernel | no |
   | front | `template_redirect` (`wp-includes/template-loader.php:23`) | `Kernel::handle()`, which calls `PublicRouteRegistrar::dispatch()`; it is the only front dispatcher, so a matched route runs once | yes, `WpRequestFactory` |
   | end | `shutdown` (`wp-settings.php:164`, `wp-includes/load.php:1302`) | `HttpKernel::terminate()`, armed by the entry that handled the main request | no |

   Signatures: `AdminRouteRegistrar::register(MenuPage $main, array $subPages): void`, `AdminRouteRegistrar::handleEarlyRequest(): void`, `AdminRouteRegistrar::renderApp(): void`, `PublicRouteRegistrar::register(): void`, `PublicRouteRegistrar::dispatch(): void`, `WpRouter::initializeContext(): void`.

   The superglobals are slashed after `plugins_loaded` (`wp-settings.php:599`), so no `Request` exists before `init`. `WpRequestFactory` refuses to build one while `did_action('init')` is `0`.

3. **Main request and sub-request.** The serving plugin is the handler the plugin registered and WordPress dispatches (`WP-011`, "Serving plugin"): its admin page, its public route on `template_redirect`, or its outermost REST route. Only that plugin's entry calls its framework kernel with `HttpKernelInterface::MAIN_REQUEST` (on the admin entry, `AdminRouteRegistrar` calls `HttpKernelInterface::handle()` of the plugin's `http_kernel`), arms `terminate()` and registers `FatalErrorHandler` and `ShutdownCleanup` once per process (WP-009). It handles one request once: the admin page is handled on `admin_init` whatever its method (rule 13). Every other handling in the request (another plugin called inside that page, a shortcode, a block, a hook, a batch item, a nested `rest_do_request()`) passes `HttpKernelInterface::SUB_REQUEST` with that plugin's own session, so the Inertia, flash and CSRF-token listeners write nothing for it, an `InertiaResponse` for it is refused (`WP-011`), and it calls no `terminate()`.

4. **A failed boot** is WP-011's: the plugin is inert, so none of these entries is registered, and the rest of the site keeps running.

### One construction of the request

5. **`Middag\WordPress\Http\WpRequestFactory` is `final readonly`, `@api`.** It is the only code under `src/` that reads a superglobal for a request or calls `Request::createFromGlobals()`.

   ```php
   public function fromGlobals(WpSurface $surface): Request;
   public function forRoute(Request $physical, string $path): Request;
   public function fromRestRequest(WP_REST_Request $request): Request;
   ```

   `enum WpSurface: string { case Admin = 'admin'; case Front = 'front'; case Rest = 'rest'; }` is `@api`. The factory does not classify the credential: whether a REST request is stateless is `WpAuthenticator::isStateless(Request $request): bool` (`middag-php-wordpress:WP-008`, rule 7), computed once per process from WordPress's state and answered for a `Request` this factory built with `fromGlobals()` or `fromRestRequest()` and registered with the authenticator (`adopt()`), never from a request attribute. The container's factory holds the authenticator and registers those two; `forRoute()` registers nothing, and neither does a factory without the authenticator (the default factories of `WpRouter` and `AdminRouteRegistrar`). Neither matters: only a REST request can be stateless, and a REST request is always converted by the container's factory in `WpRestKernel`.

   | Rule | Detail |
   |---|---|
   | `fromGlobals()` | Builds `new Request(wp_unslash($_GET), wp_unslash($_POST), [], wp_unslash($_COOKIE), $_FILES, wp_unslash($_SERVER), null)`. `$_FILES` is not slashed by WordPress, so it is not unslashed. The body is read lazily by `getContent()` from `php://input`, which is not slashed either. For PUT, DELETE and PATCH with an urlencoded body, the factory parses the body into the `request` bag on both Symfony lines (7.4 parses it in `createFromGlobals()`, 8.1 calls `request_parse_body()`). |
   | Before `init` | `LogicException`. |
   | Scheme, host and port | From the stored option `home` on front and REST requests and from the stored option `siteurl` on admin requests (`get_option()`, parsed with `parse_url()`), the rule of `middag-php-wordpress:WP-004` rule 13. The server bag gets `HTTPS`, `SERVER_NAME`, `SERVER_PORT` and `HTTP_HOST` from that URL, never from the client's `Host` header. `home_url()` and `site_url()` are not used for this, because both switch the scheme with `is_ssl()` and pass through plugin filters (`wp-includes/link-template.php:3471-3476`, `:3543`, `:3933-3934`). The factory sets no trusted proxy and reads no `X-Forwarded-*` header. |
   | Method | The request's method is Symfony's: an `X-HTTP-METHOD-OVERRIDE` header on a POST applies, `_method` applies only when the plugin enabled it. An invalid override raises `SuspiciousOperationException`, and the entry answers 400 without reaching the kernel. A request is safe only when `isMethodSafe()` and `getRealMethod()` are both safe (`middag-php-framework:FW-021`). |
   | `forRoute()` | Duplicates the physical request with the synthetic admin route path as `REQUEST_URI` (the admin registrar matches the `route` query parameter, not `/wp-admin/admin.php`), with `SCRIPT_NAME`, `PHP_SELF` and `SCRIPT_FILENAME` empty and the IIS rewrite keys (`ORIG_SCRIPT_NAME`, `IIS_WasUrlRewritten`, `UNENCODED_URL`, `ORIG_PATH_INFO`) removed: Symfony derives the base URL from the script path and strips it from the request URI, so with the physical script path a route value that names the script or its directory (`/x/wp-admin/admin.php/...`, `/wp-admin/...`) would be read as the path after the strip. The base URL is empty and `getPathInfo()` is the path. The bags are the physical request's. |
   | `fromRestRequest()` | `query` from `get_query_params()`, `request` from `get_body_params()`, `files` from `get_file_params()`, headers from `get_headers()`, content from `get_body()`, `cookies` from `wp_unslash($_COOKIE)`, the server bag from `wp_unslash($_SERVER)` with `REQUEST_METHOD` set to `get_method()`, and the route captures from `get_url_params()` into `attributes`. WordPress applies `_method` and `X-HTTP-Method-Override` to any real method (`class-wp-rest-server.php:388-391`), so `get_method()` already carries the override and `getRealMethod()` of the converted request answers it too: a GET with `_method=DELETE` is an unsafe `DELETE` for the gate. The REST bags are not unslashed again. It never calls `get_param()`, `get_params()` or `get_json_params()`: the `Request` decodes a JSON body itself (`getPayload()`). An invalid JSON body is a `RequestExceptionInterface`, so the kernel answers 400. |
   | Attributes | `WpRequestFactory::SURFACE_ATTRIBUTE` (`_middaglib_wp_surface`) and `WpRequestFactory::REST_REQUEST_ATTRIBUTE` (`_middaglib_wp_rest_request`). They are set by the factory from WordPress state and by nothing that reads client input. |
   | `_controller` | `WpRestKernel::handle()` sets the `_controller` attribute to `[$controllerClass, $action]`, so `RouterListener` does not match again (`RouterListener::onKernelRequest()`, `:123`). |

6. **Who uses it.** `AdminRouteRegistrar` (`fromGlobals(WpSurface::Admin)` once per entry, then `forRoute()`), `WpRouter::initializeContext()` (`(new RequestContext())->fromRequest($requests->fromGlobals(WpSurface::Front))`), `PublicRouteRegistrar::dispatch()`, `WpRestKernel` and the Inertia adapter. The Inertia adapter reads the request it is given: `InertiaAdapter::isInertiaRequest(Request $request): bool` reads `$request->headers->get('X-Inertia')`. The Inertia configuration and the shared props are written only by `InertiaRequestListener` on the serving plugin's main request (`WP-011`). The static `isInertiaRequest(array $server)` is not part of the class. `CsrfGuard`, `NonceDeclaration` and `WpHttpKernel` are not part of the package (`middag-php-wordpress:WP-004`).

### The kernel, the argument resolver and the response

7. **Every request, REST included, goes through the plugin's framework kernel**, the Symfony `HttpKernel` of its container, public through `middag.host_entry` (`middag-php-framework:FW-001`), as a main request or a sub-request by rule 3. The adapter ships no class that extends or reimplements `HttpKernel`, and no class named `HttpKernel` or `HttpKernelInterface`. `WpHttpKernel` is not part of the package: its platform checks move to the authenticator, capability and CSRF ports behind the gate (`middag-php-wordpress:WP-008`).
   **One route collection.** The framework's kernel matches through `RouterListener` over the container id `RouteCollection`, which `HttpKernelFactory` registers empty when the host binds none; `CorsListener` and the `middag:routes:access` command read the same id. `WpBootstrap::configure()` registers `WpRouter` (a host entry, aliased by `RouterInterface`) and binds `RouteCollection` to the router's own collection through a factory on `WpRouter::getRoutes()`, so the routes a plugin adds to its router are the routes the kernel matches, the CORS preflight resolves and the access report lists. Binding the collection is what keeps one source of truth; the alternative of leaving `RouteCollection` empty and copying the registrar's match into the request was rejected because the CORS listener and the access command would then read an empty collection.

   **The admin entry matches once.** On the admin entry the match happens once, in `AdminRouteRegistrar`, not again in `RouterListener`. The registrar takes the kernel's own URL matcher (`HttpKernelFactory::URL_MATCHER_ID`, a `RedirectingUrlMatcher` over that one `RouteCollection` and the shared `RequestContext`; `WpAccessCheck` verifies the reference), syncs the context from the request as `RouterListener` does, and calls `matchRequest()` on the very request the kernel will handle: route conditions read that request, and a trailing-slash or scheme mismatch is the matcher's redirect, as in the kernel. The approved match is written into the request's attributes by Symfony's own `RouterListener` code, fed that match, so the attributes are the ones the kernel's listener would set; the kernel's `RouterListener` then sees `_controller` and skips matching. The kernel therefore runs exactly the route the gate decided (`WP-008` rule 23): a second match could read a different route (a condition, an order of routes, a redirect) from the one the registrar bound to its page and decided. A request without `_route` and `_controller` after the registrar's match is never handed to the kernel: the entry answers 404, so the late match never runs. The admin entry never answers a redirect of the matcher: the routed request has no base URL, so the redirect's target would be a front-end URL, a scheme redirect would leave the scheme of the admin (an `https` admin sent to `http`), and a trailing slash cannot be spelled through the entry, which trims the `route` value. A trailing-slash or scheme redirect therefore answers the same 404 as a path that matches nothing, on the page's own routes too; an admin route declares no trailing slash and no `schemes` other than the admin's. A matcher failure (a route condition that throws, a missing expression language) is the kernel's 500 only when the page's own routes fail alone: the entry matches again over the routes of the requested page, and when they match, miss or answer 405 there, the failure came from another page's route and the entry answers that same 404, so a 500 never tells that a route of another page exists. The collection is still the one shared object, read by the matcher, the CORS listener and `middag:routes:access`.
8. **REST arguments come from the framework `ArgumentResolver`** (`middag-php-framework:FW-019`). An action types `Request` for the converted request, takes each route capture as a named scalar, and may use `#[MapRequestPayload]` and `#[MapQueryString]`. An action that needs the WordPress object types `WP_REST_Request`: `WpRestRequestValueResolver` (`@internal`, tag `controller.argument_value_resolver`, priority 110; `supports` through `resolve(Request $request, ArgumentMetadata $argument): iterable`) resolves it from `REST_REQUEST_ATTRIBUTE`: the action gets the very object WordPress handed to the route callback. `WpBootstrap::configure()` registers it. On a request without the attribute (admin, front end) the argument is left to the next resolver, so only a nullable or defaulted `WP_REST_Request` argument works there. `WpRestKernel` has no argument resolution, middleware chain or invocation of its own, and `RestRouteMiddlewareInterface` is not part of the package: `#[Middleware]` runs through the framework's route middleware listener (`middag-php-framework:FW-001`).
9. **REST signatures.** The WordPress types stay at the edge, as `middag-php-framework:FW-001` fixes:

    ```php
    public function handle(string $controllerClass, string $action, WP_REST_Request $request): WP_REST_Response;
    public function authorize(string $controllerClass, string $action, WP_REST_Request $request): true|WP_Error;   // WP-008
    public function registerRoute(string $apiNamespace, string $path, array $methods, string $controllerClass, string $action): void;
    ```

    `handle()` converts with `fromRestRequest()`, calls `HttpKernel::handle($request, $type)` with the type of rule 3, and converts the `Response` back. A `JsonResponse` becomes `WP_REST_Response` with the decoded body as `data`, the status and the headers, so `_fields`, `_embed`, `rest_post_dispatch` and the other core filters keep working. Any other `Response` (`StreamedResponse`, `BinaryFileResponse`, a body that is not JSON) is carried by the `WP_REST_Response`, and the `rest_pre_serve_request` filter (`class-wp-rest-server.php:515`) hands it to `WpResponseEmitter` and answers `true`, so WordPress echoes nothing and the body streams. A main request terminates on `shutdown`: `handle()` registers `HttpKernel::terminate($request, $response)` once. `WpRestKernel` owns two WordPress filters besides the route callbacks: `rest_pre_serve_request` (above) and `rest_authentication_errors` at priority 100, which records WordPress's authentication result for the gate (`middag-php-wordpress:WP-008`).
10. **Errors keep one vocabulary.** A refusal or a failure inside the kernel is rendered by the framework renderer (`middag-php-framework:FW-010`) and reaches WordPress as a `WP_REST_Response` with the envelope as `data`. A `WP_Error` that this adapter creates (the permission callback of `middag-php-wordpress:WP-008`, a request that fails to convert) carries the same `error` and the same `status` as the envelope: `new WP_Error($code, $message, ['status' => $status, 'error' => $code])`, where `$code` is `ErrorCode::resolve($status, $declared)`. `rest_convert_error_to_response()` (`wp-includes/rest-api.php:3416`) therefore gives a client the same `error` whatever layer refused.

### Emission

11. **`Middag\WordPress\Http\WpResponseEmitter` is `final`, `@api`.** It implements `Middag\Framework\Http\Contract\ResponseEmitterInterface` (`emit(Response $response): void`) and adds no emitter interface. The five-method `Middag\WordPress\Http\Contract\ResponseEmitterInterface`, `PhpSapiEmitter` and the `terminate(): never` method are not part of the package.

    ```php
    public function __construct(?LoggerInterface $logger = null, bool $inAdminShell = false, ?SapiInterface $sapi = null);   // $sapi: @internal test seam, PHP's own by default
    public function emit(Response $response): void;
    public function emitHeaders(Response $response): void;   // status, headers and cookies only, for the admin render split on admin_init
    public function emitBody(Response $response): void;      // sendContent() only
    ```

12. **Rules of `emit()`**, which the conformance kit of `middag-php-framework:FW-024` checks:
    - **Status** as a status line of its own, `header("<protocol> <code> <text>", true, <code>)`, with the protocol of `wp_get_server_protocol()` and the response's own reason phrase (`unknown status` for an unknown code, and the SP before it kept when it is empty, RFC 9112). Every header line passes the same code as the third argument of `header()`, as Symfony's `sendHeaders()` does: without it PHP sends 302 for a `Location` on a status other than 201 or 3xx, and 401 for any `WWW-Authenticate`. It replaces the line WordPress may have sent with `header()` (`status_header()` in `WP::handle_404()`, before `template_redirect`), which `http_response_code()` alone would not change.
    - **Header replace policy (the host exception).** For each name from `ResponseHeaderBag::allPreserveCaseWithoutCookies()`, the first value goes out with `header($line, true)` and the later values with `header($line, false)`; `Set-Cookie` always appends. Symfony's `sendHeaders()` replaces only `Content-Type`.
    - **Body** through `$response->sendContent()`. The emitter never casts the body to a string and never touches an output buffer. `StreamedResponse` and `BinaryFileResponse` stream.
    - **End of request.** It never calls `Response::send()`, `fastcgi_finish_request()` or `flush()`. WordPress owns the end of the request.
    - **Headers already sent.** It skips status, headers and cookies, still emits the body, and logs one warning with the file and line that `headers_sent()` reports. With `$inAdminShell` true the entry expects this state and the log is at `debug`.
13. **Which entry ends the request.** WordPress has queued headers before the plugin runs: `nocache_headers()` in `wp-admin/admin.php:37` (`wp-includes/functions.php:1538-1551`), the `Content-Type` of `wp-admin/admin-header.php:14`, and `WP::send_headers()` (`wp-includes/class-wp.php:435`) for the front. The policy replaces them with the response's, so one `Cache-Control` goes out.
    - Every request of the plugin's admin page, front route and REST route is handled once, before WordPress output: on `admin_init`, on `template_redirect`, or in the REST callback. The admin entry builds the request once through `WpRequestFactory` and calls `HttpKernelInterface::handle()` of the plugin's `http_kernel` with `HttpKernelInterface::MAIN_REQUEST`.
    - A response that is not a 200 render for the admin shell (a redirect, a download, an error with its status, any response to a non-safe method or to an Inertia XHR) is emitted there, the kernel's `terminate()` runs (when the kernel is `TerminableInterface`), and the entry ends the request: the order is emit, terminate, end. The end is an `@internal` `Closure(): never` of the entry, `exit` by default and a closure that throws in the tests. A redirect on a plain admin GET and after a POST therefore carries its `Location`.
    - A 200 render of an admin page is split on `admin_init`: its status, headers and cookies are emitted there, before `admin-header.php` prints, by the header half of `WpResponseEmitter` (the replace policy of rule 12 applies, so one `Cache-Control` and the session's `private` leave); `AdminRouteRegistrar` keeps only the body, which the `add_menu_page()` callback emits through a `WpResponseEmitter` built with `$inAdminShell` true. `terminate()` is registered on `shutdown`, and WordPress ends the page. A front route emits on `template_redirect` and ends the request. A render is a 200 HTML response (no `Content-Type`, or `text/html`) to a safe request without `X-Inertia`; a JSON 200, a streamed or file response and every other case are emitted whole on `admin_init`.
    - A `Throwable` from `emit()` or from `terminate()` is logged at `error` and not rethrown: the status and part of the body are out. A failed emit does not skip the kernel's `terminate()`, and the entry still ends the request. On REST, `rest_pre_serve_request` logs a failed emit and answers `true`, so WordPress echoes nothing after it; the kernel's `terminate()` stays armed on `shutdown`.
14. **Debug comes from WordPress, and only from `WP_DEBUG`.** `WpBootstrap::configure()` sets the parameter `kernel.debug`, which `HttpKernelFactory` reads, to `WpDebug::fromConstants()->enabled` (`middag-php-wordpress:WP-009`), which is `defined('WP_DEBUG') && WP_DEBUG === true` (`wp-includes/default-constants.php:91-94`). The environment type is never read for this decision. The flag is part of the container key (`WP-011`). Whether the `debug` member of a 5xx body (`middag-php-framework:FW-010`) is shown to this caller is decided by the renderer's own switch (`WP-009`), so `WP_DEBUG` alone never prints a trace to a response.

## Symfony reference

Versions checked (the 8.1 trees opened are v8.1.13 for http-foundation, http-kernel and dependency-injection, not the older v8.1.5 checkout of the framework): `symfony/http-foundation`, `symfony/http-kernel`, `symfony/dependency-injection` 7.4 v7.4.25 and 8.1 v8.1.13; `symfony/config` v7.4.24 and v8.1.12; `symfony/routing` v7.4.24 and v8.1.5; `symfony/psr-http-message-bridge` v7.4.24 and v8.1.0. Every line below was opened in the package. "Same" means the same line on both lines.

| Behaviour | Symfony 7.4 | Symfony 8.1 |
|---|---|---|
| `Request` is built from six bags; the constructor is `initialize()` | `http-foundation Request.php:272` | `Request.php:314` |
| `createFromGlobals()`; PUT, DELETE and PATCH urlencoded bodies are parsed with `parse_str()` on 7.4 and with `request_parse_body()` on 8.1 | `Request.php:298`, `:305-307` | `Request.php:340`, `:349` |
| `Request::create()` and `duplicate()` | `Request.php:342`, `:490` | `Request.php:372`, `:520` |
| `getMethod()` applies `X-HTTP-METHOD-OVERRIDE`; `_method` only after `enableHttpMethodParameterOverride()`; an invalid override throws | `Request.php:1267`, `:1279`, `:723` | `Request.php:1267`, `:1279`, `:753` |
| `getRealMethod()` and `isMethodSafe()` | `Request.php:1311`, `:1516` | `Request.php:1311`, `:1509` |
| `getContent()` reads `php://input` lazily; `getPayload()` decodes a JSON body | `Request.php:1570`, `:1611` | `Request.php:1563`, `:1604` |
| `RouterListener` skips matching when `_controller` is set, and adds the route parameters to `attributes` | `http-kernel EventListener/RouterListener.php:123`, `:177` | same |
| `HttpKernel::handle()`, `terminate()`; `handleRaw()` dispatches `kernel.controller`, resolves arguments, dispatches `kernel.controller_arguments` | `http-kernel HttpKernel.php:70`, `:111`; `:183`, `:187`, `:190` | `HttpKernel.php:73`, `:114`; `:187`, `:191`, `:195` |
| Route captures are read from `attributes` by the argument resolver | `http-kernel Controller/ArgumentResolver.php:50`; `ArgumentResolver/RequestAttributeValueResolver.php:25` | `ArgumentResolver.php:50`; `RequestAttributeValueResolver.php:26` |
| `sendHeaders()` replaces only `Content-Type`; other headers and cookies append | `http-foundation Response.php:344`, `:354`, `:364` | `Response.php:349`, `:359`, `:369` |
| `sendHeaders()` after headers were sent | `Response.php:316-326` | `Response.php:322-331` |
| `send()` ends with `fastcgi_finish_request()` | `Response.php:400-410` | `Response.php:405-415` |
| `sendContent()` and streamed bodies | `Response.php:386`; `StreamedResponse.php:113`; `BinaryFileResponse.php:315` | `Response.php:391`; `StreamedResponse.php:113`; `BinaryFileResponse.php:320` |
| Header names with their case, without cookies; cookies | `ResponseHeaderBag.php:58`, `:197` | same |
| PSR-7 conversion that the entry does not use | `psr-http-message-bridge Factory/PsrHttpFactory.php:68`, `:153` | same |
| `ContainerBuilder::compile()`; `PhpDumper::dump()` | `dependency-injection ContainerBuilder.php:810`; `Dumper/PhpDumper.php:131` | `ContainerBuilder.php:808`; `Dumper/PhpDumper.php:133` |
| `ConfigCache::isFresh()`; `write()` goes through `Filesystem::dumpFile()` | `config ConfigCache.php:59`; `ResourceCheckerConfigCache.php:108`, `:113` | same |
| A port injected with `NULL_ON_INVALID_REFERENCE` is kept by the container | `dependency-injection ContainerInterface.php:29` | same |

WordPress 6.9.4 host references (paths under the WordPress root):

| Behaviour | Reference |
|---|---|
| `$_GET`, `$_POST`, `$_COOKIE`, `$_SERVER` are slashed; `$_REQUEST` is GET plus POST | `wp-includes/load.php:1285-1293` |
| `wp_magic_quotes()` runs after `plugins_loaded` | `wp-settings.php:593`, `:599` |
| `wp_unslash()` | `wp-includes/formatting.php:5813` |
| The REST server unslashes the bags, sets the raw body and authenticates before dispatch | `wp-includes/rest-api/class-wp-rest-server.php:376-380`, `:436` |
| `get_param()` search order: JSON, body, GET, URL, defaults | `wp-includes/rest-api/class-wp-rest-request.php:361-384` |
| Separate bags of `WP_REST_Request` | `class-wp-rest-request.php:514` (`get_url_params`), `:540`, `:566`, `:592`, `:642` (`get_body`), `:138` (`get_method`), `:160` (`get_headers`) |
| `register_rest_route()` and `rest_api_init` | `wp-includes/rest-api.php:34`, `:636` |
| `rest_pre_serve_request`; `rest_convert_error_to_response()` | `class-wp-rest-server.php:515`; `wp-includes/rest-api.php:3416` |
| `admin_init`; `nocache_headers()` in the admin; the admin `Content-Type` | `wp-admin/admin.php:180`, `:37`; `wp-admin/admin-header.php:14` |
| `nocache_headers()` sends with `header()` | `wp-includes/functions.php:1538-1551` |
| `WP::send_headers()`; `template_redirect` | `wp-includes/class-wp.php:435`; `wp-includes/template-loader.php:23` |
| `shutdown` action | `wp-settings.php:164`; `wp-includes/load.php:1302` |
| `is_ssl()`; `home_url()` and `site_url()` switch the scheme with it | `wp-includes/load.php:1659`; `wp-includes/link-template.php:3471-3476`, `:3543`, `:3933-3934` |
| `WP_CONTENT_DIR`; `wp_mkdir_p()`; `wp_is_writable()` | `wp-includes/default-constants.php:78-79`; `wp-includes/functions.php:2043`, `:2268` |
| `wp_get_environment_type()`; `WP_DEBUG` | `wp-includes/load.php:250`; `wp-includes/default-constants.php:91-94`; `wp-includes/load.php:578` |
| `upgrader_process_complete`; `register_deactivation_hook()` | `wp-admin/includes/class-wp-upgrader.php:987`; `wp-includes/plugin.php:902` |

## Deliberate exceptions

| Exception | Reason |
|---|---|
| `WpResponseEmitter` replaces the first value of each header and does not follow Symfony's append rule. | WordPress queues headers before the plugin runs (`nocache_headers()`, the admin `Content-Type`). Appending sends two `Cache-Control` values. The framework names this host exception (`middag-php-framework:FW-001`). |
| The emitter sends a status line of its own with `header()`, not only `http_response_code()`. | WordPress may already have sent a status line with `header()` (`status_header()` in `WP::handle_404()` runs before `template_redirect`), and PHP keeps a line sent that way against `http_response_code()`: a public route's 200 would leave as WordPress's 404. |
| The emitter never calls `fastcgi_finish_request()` or `flush()`. | WordPress runs `shutdown` hooks and Action Scheduler's queue runner after the response, and owns the end of the request. |
| The emitter built for the admin shell logs the headers-already-sent case at `debug`, not at `warning`. | In the admin shell every response is emitted after `admin-header.php` printed output, so the state is expected. A warning on every page view would hide a real one. The default emitter, the one the kit runs, warns. |
| `fromRestRequest()` does not unslash and does not use `get_param()`. | WordPress already unslashed these bags (`class-wp-rest-server.php:376-380`). Unslashing twice removes real backslashes from user input. `get_param()` lets a query key shadow a route capture. |
| A request that must carry a status or header is handled on `admin_init` or `template_redirect`, and the entry ends the request (`exit`) after the emit and the kernel's `terminate()`. | WordPress's own page render would print output before the plugin's redirect could set `Location`. The only way to keep the redirect after a POST is to answer before WordPress prints. |
| The factory takes the scheme, host and port from the stored `home` or `siteurl` option, not from the request with Symfony's trusted hosts. | WordPress configures its own URLs and has no trusted-host list; a forged `Host` header must change nothing. `Request::setTrustedHosts()` is never called by a plugin (`middag-php-framework:FW-016`). |

## Tests that prove it

Test classes live under `tests/` of `middag-io/wordpress`.

| Clause | Test | State |
|---|---|---|
| The kernel, the boot, the build order, the dump and the two-plugins cases are WP-011's tests; this record adds the entries | tests/Runtime/KernelTest, tests/Runtime/TwoPluginsOneRequestTest (WP-011) | coded |
| Only the serving plugin's entry handles a main request; another plugin's handling is a sub-request with the session and writes no Inertia state | tests/Runtime/ServingPluginTest::onlyTheServingEntryHandlesAMainRequest, ::anotherPluginInsideThePageIsASubRequestWithItsOwnSession (WP-011) | coded |
| The origin, scheme included, comes from the stored `home` option on front and REST and from the stored `siteurl` on admin, not from `is_ssl()`; a forged `Host` changes nothing; `siteurl` different from `home` gives each surface its own URL; no trusted proxy is set | tests/Http/WpRequestFactoryTest::theOriginIsTheSiteUrlPerSurface, ::aForgedHostHeaderChangesNothing, ::siteurlDifferentFromHomeGivesEachSurfaceItsUrl, ::aTlsProxyWithIsSslFalseKeepsTheStoredScheme, ::noTrustedProxyIsSet | coded |
| `fromRestRequest()` carries the cookies and the server bag, with `REQUEST_METHOD` from `get_method()`; a GET with `_method=DELETE` is unsafe for the gate | tests/Http/WpRequestFactoryRestTest::cookiesAndServerAreCarried, ::aMethodOverrideIsTheRealMethod | coded |
| The admin early entry does nothing in `admin-post.php`, `admin-ajax.php` or another script, or for a slug of another plugin | tests/Admin/AdminRouteRegistrarEntryTest::theEarlyEntryActsOnlyOnItsOwnAdminPhpPage | coded |
| `WpRestKernel` registers `rest_authentication_errors` at priority 100 and `rest_pre_serve_request` once each | tests/Http/WpRestKernelHandleTest::registersItsTwoFiltersOnce | coded |
| The factory sets no credential attribute and no credential class exists | tests/Architecture/NoCredentialAttributeTest::theFactorySetsNoCredentialAttribute | coded |
| Entry lines: the plugin's `wire()` wires the documented hooks, and no `Request` is built on `plugins_loaded` | tests/Runtime/Composition/WireEntriesTest::wireAddsTheDocumentedHooks, ::noRequestIsBuiltBeforeInit | coded |
| `fromGlobals()` unslashes query, body, cookies and server; `$_FILES` and the raw body are not unslashed | tests/Http/WpRequestFactoryTest::fromGlobalsUnslashesQueryBodyCookiesAndServer, ::filesAndRawBodyAreNotUnslashed | coded |
| `fromGlobals()` refuses to run before `init` | tests/Http/WpRequestFactoryTest::fromGlobalsRefusesToRunBeforeInit | coded |
| Urlencoded PUT, DELETE and PATCH bodies fill the `request` bag on both Symfony lines | tests/Http/WpRequestFactoryTest::urlencodedPutDeleteAndPatchBodiesFillTheRequestBag | coded |
| A method override never makes an unsafe request safe; an invalid override answers 400 before the kernel | tests/Http/WpRequestFactoryTest::aMethodOverrideNeverTurnsAnUnsafeRequestIntoASafeOne, ::anInvalidOverrideAnswers400, tests/Admin/AdminRouteRegistrarEntryTest::anInvalidMethodOverrideAnswers400AndNeverReachesTheFallback | coded |
| `forRoute()` retargets the URI and keeps the bags | tests/Http/WpRequestFactoryTest::forRouteRetargetsTheUriAndKeepsTheBags | coded |
| `forRoute()` leaves no script path, so the path info is the path whatever it spells | tests/Http/WpRequestFactoryTest::forRouteReadsThePathWhateverItSpells | coded |
| `fromRestRequest()` puts captures in `attributes` only, and a query or body key never shadows a capture | tests/Http/WpRequestFactoryRestTest::routeCapturesGoToAttributesOnly, ::aQueryOrBodyKeyNeverShadowsACapture | coded |
| `fromRestRequest()` uses the raw body, does not unslash twice and never calls `get_param()` | tests/Http/WpRequestFactoryRestTest::bodyIsTheRawGetBody, ::restBagsAreNotUnslashedAgain, ::getParamIsNeverCalled | coded |
| An invalid JSON body answers 400 | tests/Http/WpRequestFactoryRestTest::invalidJsonBodyAnswers400 | coded |
| Only the factory reads a superglobal for a request or calls `createFromGlobals()` | tests/Architecture/NoRequestFromGlobalsOutsideTheFactoryTest::onlyTheFactoryReadsSuperglobalsForARequest | coded |
| The admin registrar, the router and the Inertia adapter take the request from the factory | tests/Admin/AdminRouteRegistrarEntryTest::usesTheFactoryOncePerEntry, tests/Http/Routing/WpRouterContextTest::contextComesFromTheFactory, tests/Http/Inertia/InertiaSharedPropsRequestTest::sharedPropsReadTheRequestFromTheFactory | coded |
| Inertia detection reads the header bag; the static array form does not exist | tests/Http/Inertia/InertiaSharedPropsRequestTest::inertiaDetectionReadsTheHeaderBag | coded |
| The adapter ships no kernel subclass and no `HttpKernel`, `HttpKernelInterface` or `WpHttpKernel` class | tests/Architecture/NoKernelSubclassTest::noClassExtendsOrReimplementsTheKernel | coded |
| One route collection: the kernel's `RouterListener`, the `CorsListener` and `middag:routes:access` read the router's collection, so a plugin route is matched, has its CORS policy and is listed, and a path outside it is none of the three | tests/Runtime/PluginRoutesReachEveryConsumerTest::theContainerCollectionIsTheRoutersCollection, ::theKernelMatchesAPluginRouteAndRunsItsController, ::theCorsPreflightResolvesThePluginRoutePolicy, ::theRoutesAccessCommandListsThePluginRoute, ::aPathOutsideTheCollectionIsNoneOfTheThree | coded |
| Every request goes through the plugin's framework kernel; `WpRestKernel` has no argument resolution, middleware chain or invocation of its own | tests/Http/WpRestKernelHandleTest::handleBuildsTheRequestAndRunsThePluginKernel, ::argumentsComeFromTheArgumentResolver, ::noOwnMiddlewareChainOrInvocationExists | coded |
| `WpRestKernel::handle()` sets `_controller` and `RouterListener` does not match again | tests/Http/WpRestKernelHandleTest::controllerAttributeSkipsTheRouter | coded |
| A `WP_REST_Request` argument is resolved from the attribute: the action gets the object of the route callback; without the attribute, or for another type, the argument is left to the next resolver; `WpBootstrap` tags the resolver at priority 110 | tests/Http/WpRestRequestValueResolverTest::resolvesTheWordPressObjectFromTheAttribute, ::aSubclassTypeIsResolvedOnlyByAnInstanceOfIt, ::aRequestWithoutTheAttributeOrAnotherTypeIsLeftToTheNextResolver, ::theBootstrapTagsItAsAnArgumentValueResolverAtPriority110, tests/Integration/Http/RestEntryIntegrationTest::aRestActionDeclaringWpRestRequestReceivesTheObjectOfTheRouteCallback | coded |
| A JSON response becomes `data`; a non-JSON or streamed response is served through `rest_pre_serve_request` | tests/Http/WpRestKernelHandleTest::jsonResponseBecomesRestData, ::nonJsonResponseIsServedThroughRestPreServeRequest, ::streamedResponseStreams | coded |
| `terminate()` runs once on `shutdown` after a REST response | tests/Http/WpRestKernelHandleTest::terminateRunsOnShutdownOnce | coded |
| A `WP_Error` carries the same `error` and `status` as the envelope | tests/Conformance/WpRestPermissionCallbackAgreesWithTheGateTest::theWpErrorDataEqualsTheEnvelope, ::everyKitScenarioGivesTheSameOutcome | coded |
| The status line of the response, with its own text, replaces the one WordPress sent, and no `Location` or `WWW-Authenticate` header changes it: a public route's 200 after `WP::handle_404()` leaves as 200 over real HTTP | tests/Http/WpResponseEmitterTest::theStatusLineCarriesTheProtocolTheCodeAndItsText, ::theStatusLineIsSymfonysForAnUnknownOrACustomText, ::everyHeaderLineCarriesTheResponseStatus, tests/Http/WpResponseEmitterOverHttpTest::theResponseStatusSurvivesAStatusHintHeader, ::theProtocolIsTheOneWordPressReads, ::theStatusLineCarriesTheResponseText, tests/Integration/Http/FrontStatusOverHttpTest::aPublicRouteAfterHandle404AnswersItsOwnStatus | coded |
| `WpResponseEmitter` implements the framework interface only | tests/Http/WpResponseEmitterTest::implementsTheFrameworkInterfaceOnly | coded |
| First value of a header replaces, later values append, `Set-Cookie` appends, one `Cache-Control` goes out | tests/Http/WpResponseEmitterTest::firstValueReplacesAndLaterValuesAppend, ::setCookieAlwaysAppends, ::oneCacheControlReachesTheClient | coded |
| The body goes through `sendContent()`; streamed and file responses stream; output buffers are untouched | tests/Http/WpResponseEmitterTest::bodyGoesThroughSendContent, tests/Http/StreamedResponseEmissionTest::streamedAndBinaryFileResponsesStream | coded |
| The emitter never calls `send()`, `fastcgi_finish_request()` or `flush()` | tests/Http/WpResponseEmitterTest::neverEndsTheRequest | coded |
| With headers already sent, no header goes out, the body does, and one warning is logged (debug in the shell) | tests/Http/WpResponseEmitterTest::headersAlreadySentSkipsHeadersAndKeepsTheBody, ::headersAlreadySentLogsOneWarning, ::inAdminShellLogsAtDebug | coded |
| The container binds the framework's `ResponseEmitterInterface` to `WpResponseEmitter` with a private alias: the entries take the emitter by injection, and `WpResponseEmitter` itself is the host entry; the admin shell emits the kept render through `forAdminShell()` | tests/Runtime/WpBootstrapTest::theFrameworkEmitterPortIsTheWordPressEmitter, tests/Admin/AdminRouteRegistrarEntryTest::theShellEmitsTheKeptRenderThroughTheAdminShellEmitter | coded |
| The emitter passes the framework kit over a child web server | tests/Conformance/WpResponseEmitterConformanceTest::hostBootstrapFile (extends `ResponseEmitterConformanceTestCase`; the kit methods run inherited) | coded |
| Every admin page request is handled once on `admin_init`; a response that is not a 200 render is emitted there and ends the request; a 200 render is kept and emitted in the shell | tests/Admin/AdminRouteRegistrarEntryTest::everyPageRequestIsHandledOnceOnAdminInit, ::aRenderSendsHeadersAndCookiesOnAdminInitAndKeepsTheBody, ::earlyEntryTerminatesThenEndsTheRequest, ::aRedirectAfterPostCarriesItsLocation, ::aRedirectOnAPlainAdminGetKeepsItsLocation, ::anInertiaRequestIsEmittedOnAdminInitAndEndsTheRequest, ::anInvalidMethodOverrideAnswers400AndNeverReachesTheFallback, ::aWholeResponseTerminatesTheKernelBeforeTheEnd, ::aSplitRenderTerminatesTheKernelOnShutdown, ::aStreamedResponseIsEmittedWholeOnAdminInit, ::aFileResponseIsEmittedWholeOnAdminInit | coded |
| A throwable from `emit()` or `terminate()` is logged and not rethrown | tests/Http/EmissionFailureTest::aThrowableFromEmitOrTerminateIsLoggedNotRethrown, tests/Http/EntryResponderTest::theEntryEmitsThenTerminatesThenEnds, ::aFailedEmitIsLoggedAndTheKernelStillTerminatesBeforeTheEnd, tests/Http/Routing/FrontEmissionOrderTest::theFrontEntryEmitsThenTerminatesThenEnds, ::aFailedFrontEmitIsLoggedAndTheKernelStillTerminatesBeforeTheEnd, tests/Http/WpRestKernelHandleTest::aFailedServeIsLoggedAndNeverRethrown | coded |
| `kernel.debug` is `WP_DEBUG` only and never the environment type; the `debug` member reaches only a 5xx body and only when the renderer's switch allows it | tests/Runtime/WpBootstrapTest::debugFollowsWpDebugOnly, tests/Http/ErrorBodyDebugTest::onlyA5xxBodyCarriesDebug | planned |

## Consumer impact

**WordPress plugins (consumer plugins)**
- The plugin declares its kernel class and wires its entries in `wire()` (`WP-011`). `YourKernel::init()` without a plugin class, the `kernel()` and `buildContainer()` seams and the static `Kernel::get()` of the library's own class are gone.
- A controller action types `Request` and takes its route captures as arguments. Code that read `WP_REST_Request::get_param()` reads the captures, the query and the payload from the `Request`. A controller that returns a redirect after a POST gets its `Location`.
- A plugin whose `siteurl` and `home` differ needs nothing: each surface takes its own URL. A plugin never sets trusted proxies or trusted hosts.
- The diagnostics probe takes the plugin kernel class (`class-string<WpKernel>`) and reads its container through `container()`.

**WordPress boilerplate**
- The plugin file shows the `ABSPATH` guard, the autoloader and the `plugins_loaded` line. The plugin kernel class shows `wire()` and the container-directory constant. One test drives a REST request and an admin POST through the kernel and reads the headers back.

**Demo's WordPress shell**
- The shell enters through its own plugin kernel and the same `domain/` controllers as the standalone and Moodle shells. Its end-to-end suite adds a streamed download over REST, an admin POST that redirects, and a second plugin booted in the same request to show that the two share nothing.
