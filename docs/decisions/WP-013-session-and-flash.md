---
title: 'Session and flash on WordPress: a host session storage over user meta and transients'
status: accepted
date: 2026-12-04
last-updated: 2026-12-06
lang: en
domains: [wordpress, session, security]
deciders: [leadership]
decision: 'WpSessionStorage implements the framework HostSessionStorage with no native PHP session: a logged-in session is a user meta record keyed by the WordPress session token, an anonymous session is a transient keyed by an HMAC-signed HttpOnly SameSite=Lax cookie, both under the Symfony Session and FlashBag, rotated by the WordPress login and logout hooks, written once per response under bag keys of the plugin, size-limited and swept; a response that used the session leaves with Cache-Control private.'
related: [WP-003, WP-006, WP-007, WP-008, WP-011, middag-php-framework:FW-006, middag-php-framework:FW-015, middag-php-framework:FW-021, middag-php-framework:FW-022, middag-php-framework:FW-024, middag-php-moodle:MDL-025]
enforced_by:
  mdgstan: []
  docs: []
---

# WP-013: Session and flash on WordPress: a host session storage over user meta and transients

## Context

Every plugin on the framework needs a session for one-shot messages and the Inertia validation errors that survive a 303 redirect (FW-021). WordPress has no PHP session. Its login state is a pair of cookies and a per-user list of session tokens (`wp_get_session_token()`, `wp-includes/user.php:3631`), and its CSRF token is a nonce derived from the user and that token (`wp_create_nonce()`, `wp-includes/pluggable.php:2531`-`:2544`). The framework's contract for a host with its own session is `HostSessionStorage`, a storage the host writes, under the Symfony `Session` and `FlashBag` (FW-021). The Moodle library fills it over the PHP session Moodle opens (MDL-025). On WordPress nothing opens one, and `NativeSessionStorage` would call `session_start()` itself (`symfony/http-foundation Session/Storage/NativeSessionStorage.php:163` on 7.4, `:150` on 8.1) and ignore the rest of WordPress's request lifecycle.

Today the library has no session and no flash: nothing in `src/` reads or writes either, and a validation error or a notice that must survive a redirect has nowhere to live. Four facts shape the design.

- **Two kinds of visitor.** A logged-in user has a stable key, the session token in the `wordpress_logged_in_*` cookie (`LOGGED_IN_COOKIE`, `wp-includes/default-constants.php:289`-`:290`). An anonymous visitor has no key at all, and a public form with a validation error needs one.
- **User meta is loaded with the user.** `update_meta_cache()` (`wp-includes/meta.php:1141`) reads every meta row of a user in one query and keeps the result in the object cache, so a large session record is read by every request of that user, session or not.
- **Meta values are unslashed.** `update_metadata()` runs `wp_unslash()` on the value it stores (`wp-includes/meta.php:196`, `:222`), so a JSON string with backslashes loses them unless the caller slashes it first.
- **Transients are two things.** Without an external object cache they are two option rows with a timeout, deleted when read after expiry and by a daily event that WordPress schedules only when wp-admin loads (`wp-includes/option.php:1541`-`:1560`; `wp-admin/admin.php:112`-`:113`) and that returns at once when an external object cache is in use (`option.php:1638`-`:1642`). With one they are cache entries that the cache evicts by its own rules.

Several framework-based plugins share one request on WordPress (WP-011), so the session of one must never be readable by another.

## Decision

### The storage

`Middag\WordPress\Http\Session\WpSessionStorage` is `@api` and `final`. It implements `Middag\Framework\Http\Session\HostSessionStorage` (FW-021) directly, with the bags kept in an array that the storage fills on `start()` and drains on `save()`, as Symfony's `MockArraySessionStorage` does (`Session/Storage/MockArraySessionStorage.php:53`, `:104`, `:128`, `:133`, `:175`). It extends no native storage, so it can never reach `session_start()`, `session_regenerate_id()`, `session_destroy()` or `session_set_save_handler()`, and no class of the library calls them.

```php
public function __construct(
    HostComponentContextInterface $component,
    RequestStack $requests,
    WpAuthenticator $authenticator,
    int $anonymousIdleTtl = 7200,
    int $anonymousMaxLifetime = 43200,
    int $maxPayloadBytes = 65536,
    int $maxAnonymousPayloadBytes = 8192,
    ?string $sapi = null,           // PHP_SAPI when null
    ?Closure $headersSent = null,   // headers_sent() when null
    ?Closure $sendHeader = null,    // header('Set-Cookie: ...', false) when null
);
// $sapi, $headersSent and $sendHeader are internal test seams, outside the
// compatibility promise: a later MINOR may rename, reorder or remove them.

public function hostSessionActive(): bool;
public function supportsRegenerate(): bool;   // false
public function supportsSave(): bool;         // true
public function start(): bool;                // HostSessionInactiveException when hostSessionActive() is false
public function getBag(string $name): SessionBagInterface;   // the same exception
public function regenerate(bool $destroy = false, ?int $lifetime = null): bool;   // HostSessionOwnedException
public function setId(string $id): void;     // HostSessionOwnedException
public function setName(string $name): void; // HostSessionOwnedException
public function getId(): string;
public function getName(): string;
public function isStarted(): bool;
public function save(): void;                 // persists the bags; one write at most
public function clear(): void;                // empties the bags, which the next save() deletes
public function registerBag(SessionBagInterface $bag): void;
public function getMetadataBag(): MetadataBag;
```

- `WpBootstrap::configure()` binds it (WP-011); a consumer does not build it. The component name is the injected `HostComponentContextInterface`, the request comes from the `RequestStack`, and the stateless verdict comes from the injected `WpAuthenticator`. The last three arguments are probes for tests (the SAPI, `headers_sent()` and the `Set-Cookie` sender); the container passes none.
- **It follows the plugin's main request.** The loaded state belongs to the main request of the plugin's `RequestStack`; when that request changes (the next item of a REST batch, a second handling in the same process), the next use loads the record of the new request.
- **No plugin name in a key.** Every key, cookie name, label and hook below starts with the library's neutral marker `middaglib`, never a plugin's name (WP-002): the plugin's share of a key is its component hash or its component name.
- **`hostSessionActive()` answers from WordPress, not from the storage's own state.** It is `false` when:
  - there is no main request on the `RequestStack`;
  - the SAPI is CLI, `wp_doing_cron()` is true (`wp-includes/load.php:1781`) or the Action Scheduler queue runs (`doing_action('action_scheduler_run_queue')`, the action of both its WP-Cron and its async-request runner), so a scheduled action, an Action Scheduler run and WP-CLI never touch a session;
  - `WpAuthenticator::isStateless()` is true for the request (WP-008 rule 7): a REST request whose non-cookie credential WordPress validated has no session, in the permission callback, the kernel and a batch item alike;
  - a logged-in user's token is not known to `WP_Session_Tokens` (`wp-includes/class-wp-session-tokens.php:82`), which means the WordPress session expired or was destroyed.
  It is `true` otherwise, for a logged-in user and for an anonymous visitor on a web request.
- **Fail loud, never lose a write.** `start()` and `getBag()` throw `HostSessionInactiveException` when `hostSessionActive()` is `false`. A flash message or an attribute written in a stateless entry is an exception at the call site. `start()` also throws it for an anonymous visitor with no session cookie yet when headers are already sent (`headers_sent()`), because the cookie that would carry the new session could never leave.
- **The id belongs to WordPress.** `supportsRegenerate()` is `false`: `regenerate()`, `setId()` and `setName()` throw `HostSessionOwnedException`, and because `HostSession` checks `supportsRegenerate()` first, `HostSession::invalidate()` and `HostSession::migrate()` throw the same exception before they clear anything (FW-021). The id rotates when WordPress rotates the login (below). A plugin that wants to wipe the data calls `Session::clear()`.
- **`getName()` names the cookie that identifies the session on this request.** For a logged-in user it is `LOGGED_IN_COOKIE`, which the browser already sends. For an anonymous visitor it is the anonymous cookie below. `Request::hasPreviousSession()` tests that cookie name (`symfony/http-foundation Request.php:817`), so the framework's `FlashShareListener` reads the flash of a logged-in user and of a returning anonymous visitor, and never starts a session for a request that has neither.
- **`getId()`** returns the record key described next, which is opaque and never the cookie value or the WordPress token.
- **`save()` writes at most once per request**, and only when the bags changed since `start()` or, for an anonymous visitor, when less than half of the idle lifetime remains. A request that only reads the session writes nothing.

### Where the data lives

| | Logged in | Anonymous |
|---|---|---|
| Identity | The session token of the `wordpress_logged_in_*` cookie, from `wp_get_session_token()` | A signed cookie (below) |
| Store | One user meta row | One transient |
| Key | `_middaglib_session_<c>_<t>` | `middaglib_s<c>_<i>` |
| Expiry | The expiry of the WordPress session token | The idle lifetime, slid on a write, capped by the maximum lifetime |
| Written with | `update_user_meta()`, the JSON string passed through `wp_slash()` | `set_transient()`, with the idle lifetime as its expiration |

- `<c>` is the first 8 hex characters of `hash('sha256', componentName)`. It is the component's share of every key, so two plugins never address one record and a sweep can target one component. `<t>` is the first 32 hex characters of `hash('sha256', componentName . "\0" . blogId . "\0" . token)`, with `blogId` from `get_current_blog_id()` and `<i>` the first 40 of `hash('sha256', componentName . "\0" . id)`. The WordPress token and the cookie id are never stored in clear text, so a database read gives no usable credential.
- **No `session_start()` and no native `$_SESSION`.** The keys inside the record are the bags' storage keys, which are the plugin's: `_middaglib_<component>_attributes` and `_middaglib_<component>_flashes` (FW-021, FW-016), plus `_sf2_meta`. A change is the bags' data compared with what the store held before the bags initialized, so a bag that changes its data on load (`AutoExpireFlashBag`) is written, and the timestamps of `_sf2_meta` alone never are.
- **The payload is JSON, not PHP serialization.** The record is `{"v":1,"exp":<unix time>,"created":<unix time>,"data":{<bag key>:<bag data>}}`. A value that `json_encode()` cannot represent (an object, a resource, a float that is not finite) fails `save()` with `WpSessionPayloadException::notEncodable(string $reason)`. A session never holds a serialized PHP object, so reading it can never instantiate one.
- **Size limit.** The JSON string may not exceed `$maxPayloadBytes` (65536 by default). A larger one fails `save()` with `WpSessionPayloadException::tooLarge(int $bytes, int $limit)` and writes nothing. An anonymous record has the smaller limit `$maxAnonymousPayloadBytes` (8192 by default): every anonymous POST can create one, so an anonymous visitor cannot fill the options table with large rows between sweeps. The limit protects the user meta cache: every request of a logged-in user loads the record with the rest of the user's meta, so an unbounded session would slow requests that never use it. A plugin that stores more than a few kilobytes of session data keeps it in its own table and puts a key in the session. Both named constructors return `Middag\WordPress\Exception\WpSessionPayloadException`, which extends `WordPressAdapterException`.
- **Anonymous cookie.** The name is `_middaglib_sid_<c>`. The value is `<id>.<signature>`, where the id is `bin2hex(random_bytes(20))` and the signature, under a purpose label of its own so that no other HMAC of the site under the same salt can be replayed as one, is `hash_hmac('sha256', 'middaglib-session:' . c . ':' . id, wp_salt('nonce'))` (`wp-includes/pluggable.php:2579`), compared with `hash_equals()`. A cookie whose signature fails is ignored and a new id is issued; the server is the only issuer of ids, so a client cannot choose one. The cookie is `Cookie::create(name, value, 0, COOKIEPATH, <COOKIE_DOMAIN when it is a non-empty string, else null>, $secure, true, false, Cookie::SAMESITE_LAX)`: a browser-session cookie, `HttpOnly`, `SameSite=Lax`, and `Secure` whenever `$secure` is true, where `$secure` is `is_ssl() || str_starts_with(home_url(), 'https://')`. The flag never reads the Host header: `is_ssl()` reads `$_SERVER['HTTPS']` and the port (`wp-includes/load.php:1659`), and `home_url()` is the site's own configured URL, so a forged Host or forwarded header cannot lower it. The cookie is issued only when the session holds data at `save()`: an anonymous request that stores nothing sets no cookie and writes no transient.
- **Missing record.** A valid anonymous cookie whose transient is missing (expired or evicted) starts an empty session with the same id.
- **Absolute lifetime.** An anonymous record older than `$anonymousMaxLifetime` (43200 seconds by default) is dropped at the next read, whatever its idle time, and the visitor gets a new id when it stores data again, so a slid cookie cannot keep a session forever.

### The listener that writes the session

`Middag\WordPress\Http\Session\WpSessionResponseListener` is `@internal` and `final`:

```php
#[AsEventListener(event: KernelEvents::RESPONSE, priority: -1001)]
public function onKernelResponse(ResponseEvent $event): void;
```

- It runs on every request type (FW-021): it acts on the `kernel.response` of the plugin's outermost handling, depth 0 of the plugin's own `RequestStack`, whether that handling is the main request or a sub-request (a guest plugin inside another plugin's page, a batch item, a nested `rest_do_request()`). When the plugin's session was started it calls `Session::save()`, then adds the anonymous session cookie that the storage reports through `WpSessionStorage::pendingCookie(): ?Cookie` (`@internal`) with `ResponseHeaderBag::setCookie()` (`Cookie.php:120`, `ResponseHeaderBag.php:162`). What a sub-request wrote in the plugin's session is therefore persisted, and the cookie leaves on the response that carries the data, including a 303. A sub-request's response is not emitted by anyone (a shortcode returns a string, a batch item is folded into the batch's body), so for a sub-request the listener sends the anonymous cookie itself with `setcookie()` when headers are not sent yet; when they are, `start()` has already refused a new anonymous session ("Fail loud"), and an existing one needs no new cookie.
- It is the adapter's save listener that FW-021 asks a storage with `supportsSave()` true to register. `WpBootstrap::configure()` registers it, with `RequestSessionListener` (`kernel.request`, 128), `FlashShareListener` (120) and `SessionCacheControlListener` (`kernel.response`, -1000) of FW-021 (WP-011), through `HttpKernelFactory::registerSession()` with the host target, which also gives the CSRF verifier the storage (`useHostSession()`) and shares `csrfToken` from the verifier.
- A save that finds the identity of its record ended in the request (a login or a logout ran) writes nothing: the data of one identity never lands in the record of another.
- A request that never started the session leaves it alone: `Session` opens the storage on first use.

### Rotation at login and logout

WordPress owns the session id, and rotates it in two places. `Middag\WordPress\Http\Session\WpSessionHooks` is `@api` and `final`, and a host entry of the plugin's container that the base kernel registers once per boot (WP-011). It adds the library's three actions, and the action of the plugin's sweep when it has a collector:

```php
/** @param Closure(): WpSessionStorage $storage resolves the storage lazily, so a boot builds no storage */
public function __construct(
    #[AutowireServiceClosure(WpSessionStorage::class)] Closure $storage,
    ?WpSessionGarbageCollector $collector = null,   // its hook() runs collect()
);

public function register(): void;
```

| WordPress action | Fires | The storage does |
|---|---|---|
| `wp_login` (`wp-includes/user.php:138`), from `wp_signon()` only | After a form login | `endAnonymous()`: deletes the record of the visitor and sends the expiring Set-Cookie of the anonymous cookie |
| `set_logged_in_cookie` (`wp-includes/pluggable.php:1167`), from `wp_set_auth_cookie()` | After any login that sets the cookies, including a programmatic one that never calls `wp_signon()` | `endAnonymous()` |
| `wp_logout` (`wp-includes/pluggable.php:755`) | After a logout | `destroyLoggedIn(int $userId, string $token)`: deletes the user meta row of the session that ended, with the token from `wp_get_session_token()` |

- `endAnonymous(): void` and `destroyLoggedIn(int $userId, string $token): void` are `@internal` methods of `WpSessionStorage`. `wp_login` and `set_logged_in_cookie` read one request value, the anonymous cookie of the plugin: `WpSessionCookie::idOfTheBrowser()` checks its signature and gives only the id, which names the record to delete. `wp_logout` reads one too: `destroyLoggedIn()` obtains the token through `wp_get_session_token()`, which parses the logged-in cookie from `$_COOKIE`. These are the two sanctioned exceptions to the "system callbacks read no request input" rule of the closed host-callback table (WP-008 rule 24): each is named in that table, covers only its cookie, passes the value to no other code, and has its own test. The three hooks are otherwise system callbacks (WP-008 rule 24); the base kernel registers them at boot (WP-011).
- The anonymous data is deleted, not migrated into the logged-in session. Identity resolution prefers the logged-in token, so a surviving anonymous cookie is never read for a logged-in request, and the expired cookie is gone from the browser. A visitor who plants a cookie in a victim's browser gains nothing after the victim logs in: the victim's session is the logged-in one. The record is deleted at the login, with no option to keep it. A message that must survive a login is added after it. What a product needs on both sides of a login, such as a cart, never goes in the session: it has a row in a table of the product, and the key of that row in a cookie of the product. A key kept only in the session ends with it. The product decides, at the login, whether that row passes to the person.
- `wp_login` fires from `wp_signon()` only, which is why `set_logged_in_cookie` is hooked too: it covers every path that calls `wp_set_auth_cookie()`.
- At `wp_logout`, WordPress has already destroyed the token and sent the expiring cookies, but `$_COOKIE` still holds the old logged-in cookie (`wp_logout()` and `wp_clear_auth_cookie()` only call `setcookie()`, `pluggable.php:740`-`:756`, `:1204`-`:1250`), so `wp_get_session_token()` still answers with the old token and the key of the ended session can be computed.
- The WordPress token itself changes at each login, so the logged-in key changes with it: that is the logged-in rotation. When WordPress ends sessions in bulk (`wp_destroy_other_sessions()` and its relatives), the rows of the ended sessions become unreachable at once, and the sweep removes them once the ended token's own expiry passes (up to 14 days with "remember me"). WordPress keeps only a hash of each token, so the sweep cannot match a row to the tokens that are still live; until then the row is retained, not readable, and its key carries the protected `_` prefix.
- `setcookie()` is used only to expire the anonymous cookie when headers are not yet sent, which holds in `wp-login.php`. After headers are sent the cookie stays in the browser, and it is never read for a logged-in request.

### Flash and validation errors

- **The Symfony `FlashBag` is the flash.** `add()` appends: two messages of one level in one request are two messages. `all()` and `get()` read and clear (`symfony/http-foundation Session/Flash/FlashBag.php:47`, `:62`, `:75`). The adapter has no flash class of its own, and `AbstractController::flash()` (FW-022) writes to the bag of the current request's session through the `RequestStack`.
- **The `flash` prop is a list per level.** `FlashMessages::fromArray()` takes `FlashBag::all()` as it is (FW-021).
- **A message is consumed by the page that shows it.** The framework's `FlashShareListener` shares the `flash` prop, and the bag is read only when an Inertia page resolves it (FW-021). A redirect, a 409 with `X-Inertia-Location`, a JSON answer and a page asked ahead leave the messages where they are, so two `add('success')` in consecutive posts reach the next page as `{success: ['a', 'b']}`. The adapter has no listener for this.
- **Validation errors are not in the flash.** They are the framework's `FlashedErrors` session attribute (FW-021). The adapter reads and writes no validation state of its own. They count toward the payload limit.
- **The error bag survives the 303 path.** An Inertia write request (`POST`, `PUT`, `PATCH`, `DELETE`) with a validation failure redirects with 303 (FW-006). The session write happens on that 303 response, by the listener above, and for an anonymous visitor the cookie rides on the same response. The next `GET` loads the record at `kernel.request` priority 128, `FlashedErrors` reads and deletes the bag, and the page shows the errors once. A logged-in user's record is keyed by the WordPress session token, so the same holds without a cookie of ours.
- **`AutoExpireFlashBag`** is Symfony's choice for messages that live exactly one request whether read or not. The composition option `flash_bag` of FW-021 accepts it on WordPress through `WpPluginOptions::$flashBag`. The default stays `FlashBag`.
- **A message is data, not markup.** The adapter passes the string unchanged in the JSON prop and marks nothing as safe; the client renders flash text as text (FW-006).

### Cache-Control

- **A response that used the session is private**, whichever plugin's handling produced it; a response of a request with no serving plugin is marked `private` the same way when it used a session or took a verifier token (FW-016). The framework's `SessionCacheControlListener` (FW-021, `kernel.response`, -1000) acts when the session was used (`getUsageIndex() > 0`) or the request carries `_middag_csrf_token`. The response then carries `private`, `must-revalidate` and `max-age=0` and an `Expires` header set to the time of the response, also when the response asked for a longer `max-age`.
- **A sub-request too.** `SessionCacheControlListener` runs on the main request only, so `WpSessionResponseListener` applies the same directives to a sub-request response (a guest plugin's page or block inside another plugin's request, a REST batch item, a nested `rest_do_request()`) when the plugin's session started or `WpNonceVerifier::getToken()` handed out a nonce for that request (the attribute `WpNonceVerifier::TOKEN_ISSUED_ATTRIBUTE`). The opt-out header is honoured and removed there too. The headers reach the client only through the entry's emitter, which sends none once output has started (a block or a shortcode inside a page WordPress already printed): there the rule cannot apply, and FW-016 accepts it.
- **Also after the emitter.** The WordPress emitter replaces the first value of each header (WP-007, FW-001), and wp-admin already sends its own `Cache-Control` through `nocache_headers()` (`wp-includes/functions.php:1538`). The rule is checked on the emitted response: exactly one `Cache-Control` header leaves PHP, it carries the three directives, and the value WordPress queued earlier is replaced, not repeated.
- **Opt-out.** The `Symfony-Session-NoAutoCacheControl` header of FW-021 is honoured, and the listener deletes it from the response.
- **A cookie response is never public.** The listener runs on the response that carries the anonymous cookie, because writing the cookie started the session. Under the opt-out the route's directives stand, except on a response that carries a fresh anonymous cookie: `WpSessionResponseListener` makes it `private` and drops `s-maxage`, so a shared cache never hands one visitor's session cookie to another.

### Expiry and garbage collection

- **Logged in.** `exp` is the expiry of the WordPress session token, read from `WP_Session_Tokens::get_instance($userId)->get($token)` when the record is written. A record whose `exp` has passed is ignored and deleted when read. The row is deleted by `wp_logout`, and with the user when WordPress deletes the user and its meta (`wp-admin/includes/user.php:438`-`:440`).
- **Anonymous.** The transient expires after the idle lifetime. Without an external object cache, the rows of expired transients are deleted when read and by WordPress's own daily event, which exists only after a wp-admin request and does nothing under an external cache (`option.php:1638`-`:1642`; `wp-admin/admin.php:112`-`:113`). A site that rarely loads wp-admin would keep them, so the library sweeps its own.
- **The sweep.** `Middag\WordPress\Http\Session\WpSessionGarbageCollector` is `@api` and `final readonly`:

  ```php
  public function __construct(HostComponentContextInterface $component);

  /** The WordPress action the sweep runs on: 'middaglib_session_gc_' . sanitize_key(<component name>). */
  public function hook(): string;

  /** The same name for the lifecycle entries, which run without a container. */
  public static function hookFor(string $componentName): string;

  /**
   * Deletes the component's expired session records and returns how many.
   * Logged-in rows: pages through the component's keys in umeta_id order, $batch per query, and deletes the rows whose "exp" has passed with delete_metadata_by_mid().
   * Anonymous rows: deletes the component's expired transients, as delete_expired_transients() does (option.php:1638).
   * Under an external object cache the anonymous step does nothing: the cache evicts by its own rules.
   */
  public function collect(int $batch = 500): int;
  ```

  It reads `$wpdb` at call time. `Kernel::activate()` schedules `hook()` daily with `wp_schedule_event()` when it is not scheduled yet, and `Kernel::deactivate()` clears it with `wp_clear_scheduled_hook()` (WP-011). A plugin update runs no activation hook and a network activation schedules only on the main site, so each boot also schedules the sweep when `wp_next_scheduled()` finds none (`WpSessionHooks::register()`). It is a system callback: it reads no request input and is not gated.
- **Uninstall does not delete the records yet.** `Kernel::deactivate()` clears only the sweep's schedule, and `Kernel::uninstall()` deletes no session row: the logged-in rows (`_middaglib_session_<c>_*` in user meta) and the anonymous transients (`middaglib_s<c>_*`) stay until a plugin removes them in its `onUninstall()`. They hold flash and validation state only, the user meta rows carry the protected `_` prefix, and the transients expire on their own. A later release moves this cleanup into the library's uninstall, per site on a network.
- **Under an external object cache** an anonymous session is best-effort: the cache may evict it before its lifetime. A plugin that cannot lose an anonymous form state keeps it in its own table.

### Conformance

`tests/Integration/Http/Session/WpSessionStorageConformanceTest` (a logged-in user with a known token) and `WpAnonymousSessionStorageConformanceTest` (an anonymous visitor) extend the framework's `HostSessionStorageConformanceTestCase` (FW-024) on a real WordPress and supply `createStorage()` (a web request on the stack), `closeHostSession()` (the request popped from the stack) and `persistedAttribute()` (the record read back from user meta or the transient); the storage answers `supportsRegenerate()` with `false` and `supportsSave()` with `true`. It passes the kit's rules: `start()` and `getBag()` throw `HostSessionInactiveException` while the host session is closed; a write while it is open reaches the host store; `regenerate()`, `HostSession::invalidate()` and `HostSession::migrate()` throw `HostSessionOwnedException` before any change; `save()` persists.

## Symfony reference

Versions: 7.4 is `symfony/http-foundation` and `symfony/http-kernel` v7.4.25; 8.1 is v8.1.13. The 8.1 tree is the v8.1.13 one under `vendor-check/v81`; the framework checkout's own v8.1.5 tree has other line numbers for `Request.php` and is not the one cited. A path with one number is the same line on both. Every line was read in the vendor trees of both lines.

| Behaviour | Package and file | 7.4 | 8.1 |
|---|---|---|---|
| The session storage contract: `start()`, `isStarted()`, `getId()`, `setId()`, `regenerate()`, `save()`, `clear()`, `getBag()`, `registerBag()`, `getMetadataBag()` | `symfony/http-foundation Session/Storage/SessionStorageInterface.php` | `:29`, `:34`, `:39`, `:44`, `:83`, `:96`, `:101`, `:108`, `:113`, `:115` | same |
| An in-memory storage that keeps the bags in an array: `start()`, `save()`, `registerBag()`, `getBag()`, `loadSession()` | `Session/Storage/MockArraySessionStorage.php` | `:53`, `:104`, `:128`, `:133`, `:175` | same |
| The native storage calls `session_start()` and `session_regenerate_id()`, which this storage never reaches | `Session/Storage/NativeSessionStorage.php` | `:163`, `:213` | `:150`, `:200` |
| `Session`: constructor, `getUsageIndex()`, `clear()`, `invalidate()`, `migrate()`, `save()`, `registerBag()`, `getBag()`, `getFlashBag()` | `Session/Session.php` | `:43`, `:120`, `:92`, `:145`, `:152`, `:157`, `:194`, `:199`, `:209` | same |
| `FlashBag::add()` appends; `get()` and `all()` read and clear; `peek()` reads | `Session/Flash/FlashBag.php` | `:47`, `:62`, `:75`, `:52` | same |
| Messages that live one request whether read or not | `Session/Flash/AutoExpireFlashBag.php` | `:19` | `:19` |
| Flash-aware session type | `Session/FlashBagAwareSessionInterface.php` | `:19` | `:19` |
| Request session API; "previous session" is the cookie named by the session | `Request.php` (`getSession()`, `hasPreviousSession()`, `hasSession()`, `setSession()`) | `:799`, `:817`, `:832`, `:837` | same |
| Cookie factory and `SameSite` constants | `Cookie.php` (`create()`, `SAMESITE_LAX`, `SAMESITE_STRICT`) | `:120`, `:22`, `:23` | `:120`, `:22`, `:23` |
| Response cookie API | `ResponseHeaderBag.php` (`setCookie()`) | `:162` | `:162` |
| The session listener marks a used session's response `private`, `max-age`, `must-revalidate`; the usage-index test; the opt-out header | `symfony/http-kernel EventListener/AbstractSessionListener.php` | `:203`-`:214`, `:41` | `:203`-`:214`, `:41` |
| Kernel events `kernel.request` and `kernel.response` | `symfony/http-kernel KernelEvents.php` | `:39`, `:92` | `:39`, `:92` |
| `ResponseEvent` | `symfony/http-kernel Event/ResponseEvent.php` | `:27` | `:27` |
| `#[AsEventListener]` | `symfony/event-dispatcher Attribute/AsEventListener.php` | `:20` | `:20` |

| WordPress host fact (6.9.4) | File | Line |
|---|---|---|
| `wp_get_session_token()` reads the token from the logged-in cookie | `wp-includes/user.php` | `:3631`-`:3634` |
| `WP_Session_Tokens`: `get_instance()`, `get()`, `destroy()` | `wp-includes/class-wp-session-tokens.php` | `:49`, `:82`, `:172` |
| `wp_destroy_current_session()` | `wp-includes/user.php` | `:3653`-`:3659` |
| `wp_signon()` and the `wp_login` action | `wp-includes/user.php` | `:41`, `:138` |
| `wp_set_auth_cookie()` and the `set_logged_in_cookie` action | `wp-includes/pluggable.php` | `:1067`, `:1167` |
| `wp_logout()` destroys the session and clears the cookies, then fires `wp_logout`; `wp_clear_auth_cookie()` only sets expiring cookies | `wp-includes/pluggable.php` | `:740`-`:756`; `:1204`-`:1250` |
| `LOGGED_IN_COOKIE`; `COOKIEPATH` | `wp-includes/default-constants.php` | `:289`-`:290`; `:303`-`:304` |
| `wp_salt()`; `wp_hash()` | `wp-includes/pluggable.php` | `:2579`; `:2713` |
| `wp_create_nonce()` binds user and session token and has a logged-out filter | `wp-includes/pluggable.php` | `:2531`-`:2544` |
| `get_user_meta()`, `update_user_meta()`, `delete_user_meta()` | `wp-includes/user.php` | `:1281`, `:1309`, `:1253` |
| `update_metadata()` unslashes the value; `update_meta_cache()` loads all meta of an object; `delete_metadata_by_mid()` | `wp-includes/meta.php` | `:196`, `:222`; `:1141`; `:1017` |
| `wp_delete_user()` deletes the user's meta | `wp-admin/includes/user.php` | `:438`-`:440` |
| `set_transient()` uses the object cache when one is external, else two option rows | `wp-includes/option.php` | `:1509`, `:1541`-`:1560` |
| `delete_expired_transients()` returns under an external cache; the daily event is scheduled from wp-admin | `wp-includes/option.php`; `wp-admin/admin.php` | `:1638`-`:1642`; `:112`-`:113` |
| `wp_using_ext_object_cache()`; `wp_doing_cron()`; `is_ssl()` | `wp-includes/load.php` | `:810`; `:1781`; `:1659` |
| `nocache_headers()` | `wp-includes/functions.php` | `:1538` |
| `rest_cookie_check_errors()` treats a non-cookie user as stateless | `wp-includes/rest-api.php` | `:1120` |

## Deliberate exceptions

- **No native session, and a different store per kind of visitor (host exception).** Symfony's storage is a PHP session. WordPress has none, so the logged-in record is user meta keyed by the WordPress session token and the anonymous record is a transient keyed by a cookie of ours.
- **`regenerate()`, `migrate()` and `invalidate()` throw (host exception).** Symfony lets the application rotate the id at login. On WordPress the login rotation is WordPress's (a new token) plus the library's `wp_login`, `set_logged_in_cookie` and `wp_logout` hooks, so the storage's id is not the application's to change. The same exception holds on Moodle (MDL-025).
- **Anonymous data is dropped at login, not migrated.** Symfony's `SessionAuthenticationStrategy` migrates the session and keeps the data (FW-021). Here the anonymous id could have been planted by another party, so the data does not cross into the authenticated session.
- **JSON, not PHP serialization.** `Session` accepts any serializable value. The store rejects what JSON cannot carry, so a session never deserializes an object. A plugin that needs an object in the session stores its id and loads it.
- **`wp_logout` reads the logged-in cookie.** `destroyLoggedIn()` gets the token from `wp_get_session_token()`, which parses `$_COOKIE`. It is the single sanctioned read of request input in a system callback; WP-008's closed table names it.
- **A size limit that Symfony does not have.** The user meta cache loads the record with every request of the user. The limit is an adapter rule with a named exception, not a Symfony behaviour.
- **`getName()` is the WordPress logged-in cookie for a logged-in user.** Symfony's name is the session cookie. Using the WordPress cookie lets `hasPreviousSession()` work without a second cookie.
- **Anonymous sessions under an external object cache are best-effort.** The cache may evict an entry before its lifetime. This is the transient contract of WordPress, not a rule of the library.
- **Anonymous nonces are not bound to the anonymous session.** `wp_create_nonce()` gives a logged-out visitor the user id 0 and an empty token (`pluggable.php:2531`-`:2536`), so a logged-out nonce is not tied to one visitor. The anonymous session holds only flash and validation data, and a state-changing public route carries no ambient credential for a forged request to ride on. The CSRF rules are WP-004's and WP-008's.
- **User meta is network-wide on multisite.** The login token is network-wide too, so the key also carries the site id (`get_current_blog_id()`): each site of a network has its own record of the login, and the flash and validation errors of one site never show on another. `wp_logout` deletes the record of the site where the user logged out; the records of the other sites of the network are no longer read, because their token has ended, and the daily sweep removes them once the token's expiry passes. A plugin still keeps no authorization state in the session: the capability is read from WordPress on every request.
- **The session is shared by the plugins' hooks, not by their data.** Each plugin has its own keys, cookie name, hooks and sweep. They share nothing but the WordPress login and the `Middag\*` classes (WP-011).
- **The last write wins.** A native PHP session locks the record for the request; this storage writes once at the end of the request with no lock, so two concurrent requests of one user that both change the session keep the later write. The data is flash and validation state of one screen, which one user rarely changes in two tabs at once, and a lock on user meta or a transient would hold a row for every request of the user.
- **`max-age` is `0` also when the response asked for more.** The framework takes the stricter value (FW-021). A route that needs a cacheable response with session data sets the opt-out header and owns the consequences; a response that gives an anonymous visitor a new cookie stays `private` even then.

## Tests that prove it

| Clause | Test (class::method under `tests/` of middag-io/wordpress) | State |
|---|---|---|
| The storage implements `HostSessionStorage`, is `@api` and `final`, extends no native storage, and no class of `src/` calls `session_start()`, `session_regenerate_id()`, `session_destroy()` or `session_set_save_handler()` | `tests/Architecture/NoNativeSessionTest::wpSessionStorageImplementsTheHostContract`, `::noSourceFileCallsANativeSessionFunction` | coded |
| The kit's rules hold for the logged-in storage and for the anonymous one, on a real WordPress | `tests/Integration/Http/Session/WpSessionStorageConformanceTest` and `tests/Integration/Http/Session/WpAnonymousSessionStorageConformanceTest`: the kit's `anOpenHostSessionStartsAndKeepsAttributes`, `aWriteWhileTheHostSessionIsOpenReachesTheHostStore`, `startFailsLoudWhenTheHostSessionIsClosed`, `aWriteFailsLoudWhenTheHostSessionIsClosed`, `getBagFailsLoudWhenTheHostSessionIsClosed`, `regenerateFollowsSupportsRegenerate`, `migrateAndInvalidateFollowSupportsRegenerate`, `saveFollowsSupportsSave` | coded |
| `hostSessionActive()` is false without a request, in CLI, in cron and Action Scheduler, when `WpAuthenticator::isStateless()` is true and for an unknown token; true for a logged-in user and an anonymous web visitor; no credential attribute is read | `tests/Integration/Http/Session/WpSessionActiveTest::noRequestIsInactive`, `::cliIsInactive`, `::cronIsInactive`, `::noRequestAttributeDecides`, `::anUnknownTokenIsInactive`, `::aLoggedInUserIsActive`, `::anAnonymousWebVisitorIsActive`; `tests/Integration/Http/Session/WpStatelessEntriesTest::aStatelessRequestIsInactiveByTheAuthenticator` (over HTTP) | coded |
| `start()` and `getBag()` throw `HostSessionInactiveException` while inactive | `tests/Integration/Http/Session/WpSessionActiveTest::startAndGetBagThrowWhileInactive` | coded |
| `regenerate()`, `setId()`, `setName()`, `HostSession::invalidate()` and `HostSession::migrate()` throw `HostSessionOwnedException` before any change | `tests/Integration/Http/Session/WpSessionOwnedIdTest::regenerateThrows`, `::setIdAndSetNameThrow`, `::invalidateAndMigrateThrowBeforeClearing` | coded |
| `getName()` is `LOGGED_IN_COOKIE` for a logged-in user and the anonymous cookie otherwise, so `hasPreviousSession()` is true exactly when a session may exist | `tests/Integration/Http/Session/WpSessionNameTest::aLoggedInUserUsesTheLoggedInCookieName`, `::anAnonymousVisitorUsesTheAnonymousCookieName`, `::hasPreviousSessionIsTrueForBoth`, `::aRequestWithNeitherStartsNoSession` | coded |
| A logged-in record is a user meta row keyed by the component and the session token, written with `wp_slash()` so backslashes survive, and the token is never stored | `tests/Integration/Http/Session/WpLoggedInStoreTest::theKeyHashesTheComponentAndTheToken`, `::backslashesSurviveTheRoundTrip`, `::theTokenIsNotInTheRow` | coded |
| An anonymous record is a transient keyed by the component and a hash of the cookie id | `tests/Integration/Http/Session/WpAnonymousStoreTest::theTransientNameHashesTheComponentAndTheId`, `::theTtlIsTheIdleLifetime`, `::aMissingTransientStartsAnEmptySessionWithTheSameId` | coded |
| The anonymous cookie is signed with `wp_salt('nonce')`, `HttpOnly`, `SameSite=Lax`, `Secure` when `is_ssl()` or the `home_url()` scheme is https, and a bad signature is ignored | `tests/Integration/Http/Session/WpAnonymousCookieTest::theCookieAttributes`, `::secureFollowsIsSslOrTheHomeUrlScheme`, `::aForgedHostHeaderNeverLowersSecure`, `::aBadSignatureIsIgnoredAndANewIdIsIssued`, `::theComparisonIsConstantTime` | coded |
| No cookie and no write for an anonymous request that stores nothing; one write at most per request; a read-only request writes nothing | `tests/Integration/Http/Session/WpSessionWriteTest::anEmptyAnonymousSessionSetsNoCookie`, `::aReadOnlyRequestWritesNothing`, `::aChangedSessionWritesOnce`, `::theIdleLifetimeSlidesOnlyBelowHalf` | coded |
| The absolute lifetime drops an old anonymous record | `tests/Integration/Http/Session/WpAnonymousLifetimeTest::anOldRecordIsDroppedWhateverItsIdleTime` | coded |
| The payload is JSON; a non-encodable value fails `save()` with `notEncodable`, a record over the limit (8192 bytes for an anonymous one) fails with `tooLarge` and writes nothing; the bag keys are the plugin's; the anonymous HMAC carries its purpose label | `tests/Integration/Http/Session/WpSessionPayloadTest::theRecordIsJson`, `::anObjectIsRefused`, `::aRecordOverTheLimitIsRefused`, `::aRefusedSaveWritesNothing`, `::anAnonymousRecordHasTheSmallerLimit`, `::theBagKeysAreThePlugins`, `::theHmacCarriesItsPurposeLabel`, `::theExceptionsExtendTheAdapterException` | coded |
| `WpSessionResponseListener` saves at priority -1001 on the plugin's outermost handling, main or sub-request, and sets the anonymous cookie on that response; a new anonymous session after headers were sent throws | `tests/Integration/Http/Session/WpSessionResponseListenerTest::theListenerRunsAfterTheCacheControlListener`, `::aGuestSubRequestPersistsItsOwnSession`, `::aBatchItemPersistsTheSession`, `::aNewAnonymousSessionAfterHeadersSentThrows`, `::theCookieRidesOnTheSameResponse`, `::aNeverStartedSessionIsLeftAlone` | coded |
| `wp_login`, `set_logged_in_cookie` and `wp_logout` rotate the session: the record of the visitor is deleted, the anonymous cookie is expired, and the logged-in row of the ended session is deleted | `tests/Integration/Http/Session/WpSessionHooksTest::wpLoginExpiresTheAnonymousCookie`, `::setLoggedInCookieExpiresItForAProgrammaticLogin`, `::wpLogoutDeletesTheEndedRow`, `::theOldTokenIsStillReadableAtWpLogout`, `::anonymousDataIsNotMigrated`, `tests/Integration/Http/Session/WpLoginEndsTheVisitorTest` | coded |
| A cookie planted before login gives nothing after it | `tests/Integration/Http/Session/WpSessionFixationTest::aPlantedAnonymousIdIsUselessAfterLogin` (through wp-login.php over HTTP), `::identityResolutionPrefersTheLoggedInToken` | coded |
| The Symfony `FlashBag` is the flash: `add()` appends, `all()` and `get()` clear, `AutoExpireFlashBag` is accepted, `flash()` writes to the request's session | `tests/Integration/Http/Session/WpFlashTest::addAppends`, `::allClears`, `::autoExpireFlashBagIsAccepted`, `::controllerFlashWritesToTheRequestSession` | coded |
| The `flash` prop is a list per level, consumed only by a response that shows a page: two `add('success')` in consecutive requests arrive as `{success: ['a', 'b']}` | `tests/Integration/Http/Session/WpFlashTest::thePropIsAListPerLevel`, `::twoAddsInConsecutiveRequestsArriveAsOneList`, `::aResponseThatShowsNoPageLeavesTheMessages`, `::aFullVisitForANewVersionLeavesTheMessages`, `::aVisitToAnotherSiteLeavesTheMessages` | coded |
| The Inertia validation error bag survives the 303 redirect, for a logged-in user and for an anonymous visitor, and is shown once; the page shares the plugin's nonce as `csrfToken` | `tests/Integration/Http/Session/WpInertiaValidationRedirectTest::theErrorBagSurvivesTheSeeOtherRedirectLoggedIn`, `::theErrorBagSurvivesTheSeeOtherRedirectAnonymous`, `::theBagIsShownOnce`, `::theErrorsCountTowardsThePayloadLimit`, `::thePageSharesTheNonceAsCsrfToken` | coded |
| A sub-request response that embeds a nonce or used the session is private, `max-age=0`, `must-revalidate`, without `public` or `s-maxage`; one that embeds neither, or opted out, keeps its directives | `tests/Runtime/ServingPluginTest::aSubRequestThatEmbedsATokenIsMarkedPrivate`, `tests/Integration/Http/Session/WpSessionResponseListenerTest::aSubRequestThatUsedTheSessionIsMarkedPrivate`, `::aSubRequestThatOptedOutOrUsedNothingKeepsItsDirectives` | coded |
| A response that used the session leaves with exactly one `Cache-Control` header that is private; the opt-out is honoured; the cookie response is never public, under the opt-out too | `tests/Integration/Http/Session/WpSessionCacheControlTest::oneCacheControlHeaderLeavesPhp`, `::theDirectivesArePrivateMustRevalidateMaxAgeZero`, `::aLongerMaxAgeIsReplaced`, `::theOptOutHeaderIsHonouredAndRemoved`, `::theCookieResponseIsNeverPublic`, `::aFreshCookieUnderTheOptOutIsNeverPublic` | coded |
| Stateless entries touch no session | `tests/Integration/Http/Session/WpStatelessEntriesTest::cronAndActionSchedulerTouchNoSession`, `::anApplicationPasswordRequestTouchesNoSession`, `::aCliRunTouchesNoSession` | coded |
| A logged-in record expires with the WordPress token, and a row older than its `exp` is ignored and deleted | `tests/Integration/Http/Session/WpLoggedInExpiryTest::expIsTheTokenExpiry`, `::anExpiredRowIsIgnoredAndDeleted` | coded |
| The sweep deletes the component's expired logged-in rows in pages and its expired anonymous transients, does nothing for the transient step under an external cache, and touches no other component's rows | `tests/Integration/Http/Session/WpSessionGarbageCollectorTest::deletesExpiredLoggedInRowsInPages`, `::deletesExpiredAnonymousTransients`, `::doesNothingForTransientsUnderAnExternalCache`, `::neverTouchesAnotherComponent`, `::hookNameCarriesTheComponent` | coded |
| A row of a session WordPress ended in bulk is unreadable at once and swept once its token's expiry passes | `tests/Integration/Http/Session/WpSessionActiveTest::anUnknownTokenIsInactive`, `tests/Integration/Http/Session/WpSessionGarbageCollectorTest::aRowOfASessionEndedInBulkGoesOnceItsTokenExpiryPasses` | coded |
| The sweep is scheduled by activation, and by a boot that finds it unscheduled, and cleared by deactivation, and reads no request input | `tests/Runtime/FixturePluginLifecycleTest::activationSchedulesTheSessionSweepOnce`, `::deactivationClearsTheSessionSweep`, `tests/Architecture/SystemCallbacksReadNoRequestTest::theSessionSweepReadsNoRequestInput`, `tests/Integration/Http/Session/WpSessionHooksTest::theSweepRunsOnTheHookOfThePlugin`, `::aBootSchedulesTheSweepWhenNoActivationDid` | coded |
| Two plugins in one request have separate session records, cookies and flash | `tests/Integration/Runtime/TwoPluginsOneRequestTest::sessionsOfTwoPluginsDoNotMix`, `::eachPluginHasItsOwnAnonymousCookie`, `::flashOfOnePluginIsNotConsumedByTheOther` (WP-011, over HTTP) | coded |
| `WpBootstrap::configure()` binds the storage, the `HostSession` service over the Symfony `FlashBag`, and the four listeners, and the `Session` service is lazy | `tests/Runtime/WpBootstrapTest::bindsEveryPort` (WP-011), `tests/Http/Session/WpSessionBindingTest::registersTheFourSessionListeners`, `::theSessionServiceIsLazy` | coded |
| `wp_logout` reads one request value, the logged-in cookie through `wp_get_session_token()`, and nothing else | `tests/Integration/Http/Session/WpSessionHooksTest::wpLogoutReadsOnlyTheLoggedInCookieThroughTheTokenFunction`, `tests/Architecture/SystemCallbacksReadNoRequestTest::theLoginHooksReadOnlyTheTokenFunction` | coded |
| The sanctioned reads of `wp_login`, `set_logged_in_cookie` and `wp_logout` are named in the closed callback table of WP-008 | `tests/Architecture/HostCallbackTableTest::theSessionTokenAndTheCookieOfAVisitorAreTheOnlySanctionedReads`, `tests/Architecture/SystemCallbacksReadNoRequestTest::aLoginReadsOnlyTheCookieOfTheVisitor` (WP-008) | coded |

## Consumer impact

- **WordPress plugins built on middag-io/wordpress:**
  - read the session through `$request->getSession()` or an injected `Session`; flash with `flash()` or the `FlashBag`; use `Session::clear()` and never `invalidate()`, `migrate()` or `regenerate()`, which throw;
  - store only JSON-representable values in the session, and keep anything large in their own table with a key in the session; the record may not exceed 64 KiB by default;
  - rely on `Kernel::activate()` and `Kernel::deactivate()` to schedule and clear `WpSessionGarbageCollector::hook()` (WP-011);
  - accept that an anonymous session is best-effort under an external object cache, and that its data does not survive a login;
  - a route that must be cacheable with session data sets the opt-out header and owns the consequences; a response that gives an anonymous visitor a new cookie is still sent `private`;
  - a stateless entry (cron, Action Scheduler, WP-CLI, an Application Password request) has no session and must not call one.
  - delete the session rows in `onUninstall()` if the plugin needs them gone at uninstall: the library does not yet.
- **The WordPress boilerplate:** uses the adapter's `Session` service and has no session class or flash handling of its own; its form shows a validation error through the 303 path for a logged-in user and for an anonymous visitor; its kernel schedules the sweep through `Kernel::activate()`.
- **The demo's WordPress shell:** shows the `flash` prop and the validation error bag after a redirect, logged in and anonymous, checks the emitted `Cache-Control` of an authenticated page and of the page that issues the anonymous cookie, and shows two plugins in one request keeping separate sessions.
- **2026-12-30.** The sessions of a logged-in person are a place of personal data of the library (`middag.sessions`, FW-027), in every plugin. The export says that there is a session and until when it is valid, and nothing of what is in it. An erasure removes the records of the plugin in the whole network, and the login of WordPress goes on. The session of a visitor has no account, so nobody can ask for it, and it ends by itself. Test: `WpSessionsPlaceConformanceTest`.
- **2026-12-30.** A 409 with `X-Inertia-Location` shows no page: the browser goes to the address with a full visit. Its messages wait for the next page. Before, the ones that were already waiting were lost there, because the empty answer has the content type of HTML.
- **2026-12-31.** `Http\Session\WpSessionHooks` and `Http\Session\WpSessionGarbageCollector` are `@internal`, and no longer `@api`: the kernel registers them, and a plugin names neither. Their behaviour does not change. The closed list is `API-STABILITY.md` (WP-006, amendment of 2026-12-31).
- **2027-01-01.** A store that refuses a session. When the store does not write or delete the record, such as a row that another connection holds or an object cache that does not answer, `save()` does not throw: the page is ready by then. The log has an error with the cause, from a `LoggerInterface` that the constructor takes after the authenticator. Then, for an anonymous visitor:
  - **Who emptied the session** (no attribute and no message is left) has the cookie expired, whatever the failure was.
  - **Who changed it** goes on with another record, with a new id and its cookie, and the absolute lifetime goes on from the first one. The same process does not read the record of before again.
  - **When the other record is refused too,** the record and the cookie of before stay, and only the change is lost. So what the visitor took out of the session may come back.
  - **When only the lifetime was not saved,** the record and the cookie stay.

  The name of the other record comes after the one that is held, because a lock on a row may also cover the room before it in the index. It may be refused there too, when the next row is held. After the headers were sent a cookie cannot change, and the key of a logged-in person is the one of the login: in both, the record of before stays and the log says so. A logout logs a row that was not deleted. An object cache that does not answer when the session is read gives an empty session: who empties it then changes nothing, and the record comes back with the server. When only the row with the lifetime of a transient is refused, WordPress says that the value was saved: the record then ends at the earlier time. The response listener gives the cookie also when the controller had already called `save()`. Tests: `WpSessionStoreRefusedTest` and `WpSessionObjectCacheStoppedTest` of `tests/Integration/Http/Session`.
- **2027-01-01.** A login deletes the record of the visitor. Before, the login only expired the cookie, and the record stayed until its idle lifetime. Now `wp_login` and `set_logged_in_cookie` read the anonymous cookie of the plugin, check its signature and delete the record that it names, also after the headers were sent. There is no option to keep it, and nothing passes to the new session.
  - A cookie whose signature does not hold deletes nothing. Each plugin deletes only its own record. When one login runs both hooks, the record is deleted once.
  - When the store does not delete it, the login goes on and the log has an error with the cause. The browser drops the cookie, and the record ends by its lifetime.
  - From the login on, the same PHP request never reads or writes the record of before. Code that writes to the session before WordPress knows who the person is gets a new anonymous record, which does not pass to the login either.
  - Limits. A request of the visitor that was already running when the login happened may save its record again. In a network, only the record of the site of the login is deleted. Both records end by their lifetime.
  - Tests: `WpLoginEndsTheVisitorTest`, `WpSessionFixationTest::aPlantedAnonymousIdIsUselessAfterLogin` and `WpSessionObjectCacheStoppedTest::aLoginDeletesTheRecordOfTheVisitorWhenTheServerAnswers` of `tests/Integration/Http/Session`.
