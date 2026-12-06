---
title: 'Infrastructure ports on WordPress: mail transport, guarded HTTP client, object cache adapter, translator, plugin schema'
status: accepted
date: 2026-12-04
last-updated: 2026-12-06
lang: en
domains: [wordpress, infrastructure, mail, http, cache, translation, persistence, schema]
deciders: [leadership]
decision: 'WordPress supplies only the host piece behind each Symfony contract that FW-023 names (WpMailTransport over wp_mail, WpDestinationGuard for GuardedHttpClient, WpObjectCacheAdapter, WpTranslator) and applies the plugin schema read by SchemaAttributeReader through dbDelta(); every piece takes its product values by constructor, so several plugins in one request never read each other, and nothing reaches wp_mail, wp_remote_request or the object cache outside these classes.'
related: [middag-php-framework:FW-023, middag-php-framework:FW-024, middag-php-framework:FW-017, middag-php-framework:FW-015, middag-php-framework:FW-016, middag-php-framework:FW-022, middag-php-framework:FW-010, middag-php-moodle:MDL-028, WP-002, WP-003, WP-011, WP-013]
enforced_by:
  mdgstan: []
  docs: []
---

# WP-012: Infrastructure ports on WordPress: mail transport, guarded HTTP client, object cache adapter, translator, plugin schema

## Context

FW-023 moves mail, HTTP, cache and translation onto the contracts of the Symfony components and leaves each host one thing to supply: a mail transport, a destination guard, a cache adapter, a translator. FW-017 makes the host's own tooling create the plugin tables, and says the WordPress adapter applies the schema SQL on activation with a version tracker. FW-024 puts every one of these pieces in a port class and ships a conformance test case for it. This record says what WordPress supplies, with the WordPress behaviour that decides each rule. MDL-028 is the Moodle counterpart.

The adapter's code today sits on contracts of its own and on direct WordPress calls:

- **Mail.** `WpMailer` implements the framework's own `MailerInterface` over the `Mail` value object and calls `MailSupport::send()` (`src/Mail/WpMailer.php:37`, `:81`). `EmailSender` is a second way in: it returns `bool`, merges raw header strings and calls `MailSupport::send()` itself (`src/Mail/EmailSender.php:60`, `:82`). `withFrom()` registers `wp_mail_from` and `wp_mail_from_name` filters that stay for the rest of the request (`src/Mail/EmailSender.php:108-113`, `src/Support/MailSupport.php:53-57`), so a second plugin's mail in the same request carries the first plugin's sender. `EmailSender` concatenates the template name into a path with no check (`src/Mail/EmailSender.php:144`), and `EmailTemplate::renderFile()` catches every `Throwable` and returns an empty string, so a broken template sends an empty mail (`src/Mail/EmailTemplate.php:62-66`). `wp_mail()` itself skips an attachment it cannot add and goes on (`wp-includes/pluggable.php:555-563`), and a true return "does not automatically mean that the user received the email" (`:149-150`).
- **HTTP.** `HttpClient` calls `wp_remote_request()` (`src/Http/Client/HttpClient.php:85`), not `wp_safe_remote_request()`. `WP_Http` validates the URL only when `reject_unsafe_urls` is set, and its default is `false` (`wp-includes/class-wp-http.php:221`, `:284-285`), so the call has no destination check. mTLS goes through an `http_api_curl` action armed around the call (`src/Http/Client/HttpClient.php:24`), which is process state during the request, and a failure comes back as `MiddagInfrastructureException` after the fact.
- **Cache.** `CacheSupportPsr16` hand-writes PSR-16 over `wp_cache_*` with a generation counter in the group (`src/Support/CacheSupportPsr16.php:41`, `:103`, `:175-193`). Without a persistent object cache `wp_cache_*` lives for one request, so the adapter never hits across requests on the common site. `ttlSeconds()` accepts a TTL but the cache has no `Contracts` `get()` with stampede protection.
- **Translation.** `WpTranslator` implements the framework's own `TranslatorInterface` with `get()` (`src/Translation/WpTranslator.php:31`, `:37`). `has()` is `__($key, $domain) !== $key` (`:55`), so an entry whose translation equals its source counts as missing, a lookup before `init` triggers WordPress's early-translation notice (`wp-includes/l10n.php:1380-1387`), and there is no locale argument. The default text domain is the neutral marker `middaglib` (`:34`).
- **Schema.** `WpdbConnectionAdapter` only says WordPress "owns its schema lifecycle via dbDelta()" (`src/Database/WpdbConnectionAdapter.php:79-80`). No code reads `#[Table]` classes or calls `dbDelta()`. `VersionTracker` stores the version with `autoload = false` because "the version is only read during install/upgrade flows" (`src/Persistence/VersionTracker.php:25-26`, `:43`), which is false once the upgrade check runs on every request. `WpdbSqlDialect::table()` prepends `$wpdb->prefix` captured when the dialect is built (`src/Database/WpdbSqlDialect.php:37-44`, `src/Database/WpdbConnectionAdapter.php:60`), and has no product prefix.

WordPress facts that shape the adapters:

- **`wp_mail()` is the seam site owners hook.** It runs the `wp_mail` and `pre_wp_mail` filters (`wp-includes/pluggable.php:208`, `:231`), parses `To`, `Cc`, `Bcc` and `Reply-To` from header strings (`:365-373`), hands every other header to PHPMailer as a custom header (`:542-552`), sets `AltBody` to an empty string (`:389`) and fires `phpmailer_init` (`:619`), where SMTP plugins configure delivery. On a PHPMailer exception it fires `wp_mail_failed` and returns `false` (`:661-663`). It takes attachments as file paths, keyed by file name (`:555-563`). Since 6.9 it also takes `$embeds` (`:189`, `:176`), and a site on an older core has no such parameter.
- **`wp_http_validate_url()` is partial.** It refuses non-http(s) schemes, user info and a host with `:#?[]` (`wp-includes/http.php:563-585`), resolves the host with `gethostbyname()`, which answers IPv4 only (`:595`), refuses 127/8, 10/8, 172.16/12, 192.168/16 and 0/8 unless `http_request_host_is_external` allows the host (`:602-618`), and checks the port against `http_allowed_safe_ports` (`:643`). It does not refuse 169.254.0.0/16 (link-local and cloud metadata) or any IPv6 range. A host equal to the site's `home` host skips the address check (`:588`, `:591`).
- **`WP_Http` policy is in `block_request()`.** `WP_HTTP_BLOCK_EXTERNAL` and `WP_ACCESSIBLE_HOSTS` (with wildcards) and the `block_local_requests` filter are decided in `WP_Http::block_request()` (`wp-includes/class-wp-http.php:894-950`), reachable through `_wp_http_get_object()` (`wp-includes/http.php:20`). `https_ssl_verify` receives the URL (`class-wp-http.php:397`), and the bundle WordPress ships is `ABSPATH . WPINC . '/certificates/ca-bundle.crt'` (`:229`). Proxy settings are `WP_PROXY_HOST`, `WP_PROXY_PORT`, `WP_PROXY_USERNAME`, `WP_PROXY_PASSWORD` and `WP_PROXY_BYPASS_HOSTS` (`wp-includes/class-wp-http-proxy.php:22-26`, `:57-58`, `:171-215`). The defaults are a 5-second timeout and 5 redirects (`class-wp-http.php:181`, `:191`).
- **The object cache is persistent only with a drop-in.** `wp_using_ext_object_cache()` says whether one is loaded (`wp-includes/load.php:810`). With one, `set_transient()` writes through `wp_cache_set()` in the group `transient`; without one it writes options, and a transient without expiry is autoloaded (`wp-includes/option.php:1541-1552`). The transient name is limited to 172 characters (`:1503`). `wp_cache_flush_group()` exists in core (`wp-includes/cache.php:298`) but `wp_cache_supports('flush_group')` is the drop-in's answer (`:314`), and the whole group would go.
- **Translations are per text domain and per locale.** `switch_to_locale()` returns `false` for a locale that is not installed and reloads every loaded domain (`wp-includes/l10n.php:1835`, `wp-includes/class-wp-locale-switcher.php:75-83`, `:245-265`); `restore_previous_locale()` undoes it (`l10n.php:1876`). A lookup before `after_setup_theme` triggers the early-translation notice (`:1380`). A domain with no loaded catalogue answers with `NOOP_Translations` (`:1417-1430`), whose `translate()` and `translate_plural()` give the source back (`wp-includes/pomo/translations.php:494`, `:532`). Since 6.5 a domain loaded by the l10n controller answers with `WP_Translations`, which has only `__get()`, `translate_plural()` and `translate()` and no `translate_entry()` (`wp-includes/l10n/class-wp-translations.php:56`, `:116`, `:139`); its controller's `translate()` and `translate_plural()` return `false` for a string no loaded file holds, and `translate_plural()` tries `singular\0plural` before the singular alone (`wp-includes/l10n/class-wp-translation-controller.php:263-275`, `:297-320`). A legacy `Translations`/`MO` object, still placed by a loader on `override_load_textdomain`, answers `translate()` and `translate_plural()` with the source on a miss (`wp-includes/pomo/translations.php:147`, `:198`).
- **`dbDelta()` diffs, and it also alters.** It parses `CREATE TABLE` statements (`wp-admin/includes/upgrade.php:2907`, `:2936`), adds missing columns and indexes (`:3235`, `:3314`), and also runs `ALTER TABLE ... CHANGE COLUMN` for a changed type (`:3208-3210`) and `ALTER COLUMN ... SET DEFAULT` for a changed default (`:3219-3221`). With `$execute = false` it returns those messages and runs nothing (`:3322-3328`). It does not manage foreign keys. It is not loaded on a front request; the file must be required first. Activation runs `activate_{plugin}` once, in the request that activates the plugin, after the plugin file was included (`wp-admin/includes/plugin.php:673`, `:703`), and a silent activation, as during an update, does not fire it (`:696`).
- **A site has several table namespaces.** `$wpdb->prefix` changes on `switch_to_blog()` (`wp-includes/class-wpdb.php:245`, `:1004`, `wp-includes/ms-blogs.php:500`), and the prefix accepts only letters, digits and underscores (`class-wpdb.php:1006`).

## Decision

### Scope and isolation

1. Every class below takes what belongs to the product (text domain, cache group, cache namespace, table prefix, option name, schema classes, component) by constructor. None reads a library static, the `HostContext` slot or a neutral default marker, and none stores state in a static. Two plugins in one request each build their own instances from their own container (FW-015, FW-016, FW-022, WP-011).
2. `WpBootstrap::configure()` (WP-011) binds, from `WpProductOptions`: the mail transport, the destination guard, the HTTP client, the translator (text domain from `textDomain`, else the component name), the probe, `ViolationKeyMap`, `cache.app` (a `WpObjectCacheAdapter` over `cacheGroup`), and the schema objects: `WpTableNames` over `tablePrefix`, `VersionTracker` over `versionOption()`, `WpDbDeltaSchemaBuilderAdapter` and `WpMigrationRunner`. `\wpdb` reaches them through the runtime factory of WP-011. Every definition is dumpable: arguments are scalars, services and class names, never a closure, and no value WordPress decides at run time.
3. Outside `WpMailTransport`, nothing in `src/` calls `wp_mail()`. Outside `WpDestinationGuard` and `WpHttpOptions`, nothing calls `wp_remote_*`, `wp_safe_remote_*`, `wp_http_validate_url()` or `WP_Http`. Outside `WpObjectCacheAdapter`, `CacheSupport` and `TransientSupport` (the host seams of the support layer, not ports), nothing calls `wp_cache_*`, `get_transient()` or `set_transient()`.

### Mail: `WpMailTransport`

4. `Middag\WordPress\Mail\WpMailTransport` (`final`, `@api`) extends `Middag\Framework\Mail\Transport\AbstractHostTransport` (FW-023):

   ```php
   public function __construct(?EventDispatcherInterface $dispatcher = null, ?LoggerInterface $logger = null);
   protected function acceptedRecipients(Email $email): array;   // list<Address>: To, Cc and Bcc
   protected function deliver(Email $email, Envelope $envelope): void;
   public function __toString(): string;                         // 'wordpress://wp_mail', no credential
   ```

   The framework's checks run first: the message must be an `Email`, every envelope recipient must be in `acceptedRecipients()`, and no subject or header value contains CR or LF. `Symfony\Component\Mailer\Mailer` is bound over this transport by the framework (FW-023).
5. `acceptedRecipients()` returns the To, Cc and Bcc addresses of the `Email`, because `wp_mail()` takes all three (`pluggable.php:365-373`). An envelope recipient that comes from none of the three headers (an envelope given by the caller, an address a listener added) throws `TransportException` naming the address, before anything is sent.
6. `deliver()` throws `TransportException` for each of these, before `wp_mail()` is called:
   - an inline part (disposition `inline`: `Email::embed()`, `embedFromPath()`, `DataPart::asInline()`), because the transport sends the same `Email` with the same result on every supported core, and only 6.9 and later accept `$embeds`;
   - an attachment whose file is not readable, or whose path contains `..` or a NUL byte, because `wp_mail()` skips an attachment it cannot add and sends the rest;
   - more than one From address, because `wp_mail()` keeps the last `From` line while the sender check reads the first;
   - an address of From, To, Cc, Bcc or Reply-To whose addr-spec contains `,`, `"`, `[`, `]`, `(`, `)`, `<`, `>`, `;`, `\`, whitespace or a control character, because `wp_mail()` splits those headers on every comma and ignores quoting (`pluggable.php:367-374`): a quoted local part (`"x,eve@evil.test,y"@example.com`) or a domain literal (`a@[x,eve@evil.test,y]`) that Symfony accepts would add a recipient beyond the envelope and drop the approved one;
   - a `Sender` header, or an envelope sender, that differs from the From address, because `wp_mail()` has no return-path argument (`setFrom(..., false)`, `pluggable.php:447`).
   - a From display name that contains `<`, `>` or `"`, because `wp_mail()` reads the From name up to the first `<` and strips every `"` (`pluggable.php:330-341`), so the name or the From address it reads would not be the one given;
   - a header whose name holds any character other than an ASCII letter, a digit or a hyphen (checked first, before the names below), because Symfony accepts any of `!` to `~` in a name, a `:` too, and `wp_mail()` splits each header line on its first `:` (`pluggable.php:321`): a header named `Bcc:x` with the value `<eve@evil.test>` would add a Bcc recipient beyond the envelope, `From:x` would replace the sender, and `Return-Path:x`, `X:Resent-To` or `To:x` would pass the checks on the whole name;
   - a header whose value, as encoded for the line, holds a CR, LF or NUL (Symfony folds a long RFC 2047 value over several lines), so every line handed to `wp_mail()` is one header; PHPMailer would drop such a line without a word (`PHPMailer::addCustomHeader()`);
   - a header named `Return-Path` or starting with `Resent-` (`Resent-To`, `Resent-Cc`, `Resent-Bcc`, `Resent-From`, `Resent-Sender`, ...), compared case-insensitively, even when its address is the From address, because `wp_mail()` hands it to PHPMailer as a custom header (`pluggable.php:542-552`) and a `sendmail -t` delivery may take the return path or the recipients from it, beyond the envelope.
7. **Body.** An `Email` with an HTML body sends `Content-Type: text/html; charset=UTF-8` and the HTML as the message. When it also has a text body, the transport sets `AltBody` to it: it registers one `phpmailer_init` action immediately before the `wp_mail()` call and unregisters it in a `finally`; the action acts only while that call runs and only on the PHPMailer whose `Body` equals the HTML it was given, so mail another plugin sends from a filter during the call is untouched. An `Email` with only a text body sends `text/plain; charset=UTF-8`.
8. **Headers.** `From`, `Reply-To`, `Cc` and `Bcc` go as RFC header lines. Every other header of the `Email` except `To`, `Subject`, `Date`, `Message-ID`, `MIME-Version`, `Content-Type` and `Content-Transfer-Encoding` (and `Return-Path` and `Resent-*`, refused by rule 6) goes through unchanged as a `Name: value` line, so `List-Unsubscribe` and `X-` headers survive. The framework has already refused CR and LF in raw values; a name outside `[A-Za-z0-9-]` and a value that spans lines once encoded are refused by rule 6. An address goes as one RFC 5322 mailbox: a display name is a quoted string with an inner `"` or `\` escaped, and an address without one goes bare. `wp_mail()` splits `Reply-To`, `Cc` and `Bcc` on every comma and ignores quoting (`pluggable.php:367-374`), so a comma in one of those display names would add a recipient beyond the envelope: it throws `TransportException` before `wp_mail()` is called. A CR, LF or NUL in any display name throws too.
9. **Attachments.** A part backed by a file goes by its path with its file name as the array key. A part whose body is in memory is written to a file made by `wp_tempnam()` in `get_temp_dir()` and deleted in a `finally`.
10. **Failure.** The transport registers a `wp_mail_failed` listener for the call and removes it in a `finally`. A `false` return throws `TransportException` naming the recipients and the message of the captured `WP_Error` (`pluggable.php:453`, `:661`). Nothing is partly sent: one `wp_mail()` call carries the whole message.
11. **Templates.** `Middag\WordPress\Mail\EmailTemplateBuilder` (`final readonly`, `@api`) builds an `Email` from a template file; it sends nothing:

    ```php
    public function __construct(HostComponentContextInterface $component);
    public function build(string $template, array $data = []): Email;   // @throws MiddagInfrastructureException
    ```

    `$template` matches `[a-z0-9_-]+(/[a-z0-9_-]+)*`; any other value throws. The builder looks for `<basePath>/templates/emails/<template>.php` first and then `<stylesheet directory>/templates/emails/<template>.php`; `plain/<template>.php` beside either one gives the text body. A template renders in an isolated scope that sees only `$view`. A missing template, or a template that throws, throws `MiddagInfrastructureException` after the output buffer is discarded; it never returns an empty body. The caller sets recipients, subject and From on the returned `Email` and sends it through `Symfony\Component\Mailer\MailerInterface::send()`.
12. `EmailSender`, `EmailTemplate`, `WpMailer` and `MailSupport` do not exist, with no alias. There is no bulk method (a loop of `send()` calls is the caller's) and no `withFrom()`: the sender is the `From` header of the `Email`.
13. `WpMailTransport` runs `MailTransportConformanceTestCase` (FW-024).

### HTTP: `GuardedHttpClient` with `WpDestinationGuard`

14. The WordPress HTTP client is Symfony's client behind FW-023's `GuardedHttpClient`, configured with `WpDestinationGuard`. `Middag\WordPress\Http\Client\WpHttpClientFactory` (`final`, `@internal`) builds it at run time:

    ```php
    public static function create(): HttpClientInterface;   // new GuardedHttpClient(HttpClient::create((new WpHttpOptions())->toArray()), new WpDestinationGuard())
    ```

    `WpBootstrap::configure()` binds `Symfony\Contracts\HttpClient\HttpClientInterface` with that factory, so the dump holds the call and never the options: the proxy password and the `https_ssl_verify` answer are read when the client is first built in a request. No class wraps `WP_Http`, `wp_remote_request()` or a `WP_HTTP_Requests_Response`. Domain code type-hints `HttpClientInterface` or the PSR-18 `ClientInterface`; `HttpClientFactory::createPsr18()` derives the PSR-18 client.
15. `Middag\WordPress\Http\Client\WpHttpOptions` (`final readonly`, `@api`) builds the inner client's options:

    ```php
    public function __construct(float $timeout = 5.0, int $maxRedirects = 5);
    public function toArray(): array;   // array<string, mixed>
    ```

    - `cafile` is `ABSPATH . WPINC . '/certificates/ca-bundle.crt'`, so a host with a stale system bundle works.
    - `verify_peer` and `verify_host` come from `apply_filters('https_ssl_verify', true, '')`: `false` turns both off, a string is used as the `cafile`. The filter is applied once, when the client is built, with an empty URL; a site that needs a per-host answer passes `verify_peer` or `verify_host` on the request.
    - `timeout` and `max_redirects` default to WordPress's own 5 seconds and 5 hops. `max_duration` is not set.
    - With a proxy (rule 19), `proxy` is `http://[user:pass@]WP_PROXY_HOST:WP_PROXY_PORT` and `no_proxy` is `WP_PROXY_BYPASS_HOSTS` with a leading `*.` written as `.`, plus `localhost` and the `siteurl` host.
    - Mutual TLS uses Symfony's own options on the request or in the options array: `local_cert`, `local_pk` and `passphrase`. A cURL handle is never touched.
16. `Middag\WordPress\Http\Client\WpDestinationGuard` (`final`, `@internal`, bound by `WpBootstrap::configure()`) implements `Middag\Framework\Http\Client\DestinationGuardInterface`:

    ```php
    public function __construct(?\Closure $resolve = null);   // $resolve(string $host): string, the DNS seam; default: first A record, else first AAAA record
    public function pin(string $host, string $url): string;
    public function assertConnected(string $ip, string $url): void;
    ```

    `pin()` runs on the first request and on every followed redirect, in this order, and throws `Symfony\Component\HttpClient\Exception\TransportException` at the first refusal:
    1. `wp_http_validate_url($url)` is `false`: scheme, user info, host characters and port are refused, and an address in 127/8, 10/8, 172.16/12, 192.168/16 or 0/8 is refused unless `http_request_host_is_external` allows the host;
    2. `_wp_http_get_object()->block_request($url)` is `true`: `WP_HTTP_BLOCK_EXTERNAL`, `WP_ACCESSIBLE_HOSTS` and `block_local_requests` are honoured;
    3. the host is a literal IP, or `$resolve($host)` gives the address, and `Symfony\Component\HttpFoundation\IpUtils::isPrivateIp()` is true for it, unless the host equals the `home` host or `http_request_host_is_external` allows it. This is the check `wp_http_validate_url()` lacks: link-local and cloud-metadata addresses and every IPv6 range. Nothing is resolved a second time for this decision.
    `pin()` returns that address and `GuardedHttpClient` sets `$options['resolve'][$host]` to it, so the connection goes where the check looked (FW-023).
17. `assertConnected($ip, $url)` runs on every `primary_ip` that `on_progress` reports. It throws `TransportException` when `$ip` is private and the host is neither the `home` host nor allowed by `http_request_host_is_external`. It keeps no state between calls, so concurrent responses never read each other.
18. A refused destination and a transport failure throw `TransportExceptionInterface`; a 4xx or 5xx status throws when the content or status is read, unless `getContent(false)` is used. No WordPress code returns `null`, a `WP_Error` or a decoded error body (FW-023).
19. **Proxy.** When `WP_PROXY_HOST` and `WP_PROXY_PORT` are defined and `(new WP_HTTP_Proxy())->send_through_proxy($url)` is true, the proxy resolves the name: `pin()` runs steps 1 and 2 and returns the empty string, which `GuardedHttpClient` reads as "no pin", and `assertConnected()` accepts only the proxy's own address (a literal `WP_PROXY_HOST`, or its first resolved address). The proxy must block private destinations itself. Where the guard says "no proxy" and the client proxies (the `pre_http_send_through_proxy` filter is not reflected in `no_proxy`), the connected address is the proxy's, which is refused as private or unequal: the request fails closed.
20. The guard has no switch to turn it off, in options, constants or filters other than the two WordPress itself defines (`http_request_host_is_external`, `block_local_requests`). A product that must reach an internal service allows that host through `http_request_host_is_external`, as for any WordPress request.
21. `GuardedHttpClient` with `WpDestinationGuard` runs `HttpClientDecoratorConformanceTestCase` (FW-024), with `$resolve` a table the test controls. Plugin tests use `Symfony\Component\HttpClient\MockHttpClient`, not WordPress filters.

### Cache: `WpObjectCacheAdapter`

22. `Middag\WordPress\Cache\WpObjectCacheAdapter` (`final`, `@api`) extends `Symfony\Component\Cache\Adapter\AbstractAdapter`:

    ```php
    public function __construct(string $group, string $namespace = '', int $defaultLifetime = 0, int $noExpiryTransientLifetime = 2592000);
    protected function doFetch(array $ids): iterable;
    protected function doHave(string $id): bool;
    protected function doDelete(array $ids): bool;
    protected function doClear(string $namespace): bool;
    protected function doSave(array $values, int $lifetime): array|bool;
    ```

    The constructor is public because the parent's is `protected`. `$group` matches `[a-z0-9_]{1,40}`; anything else, including the empty string, throws `Middag\WordPress\Exception\WordPressAdapterException` at construction, and the adapter never falls back to memory. `WpBootstrap::configure()` binds it as `cache.app` with the group the consumer passes as the `$cacheGroup` option of the `WpBootstrap` constructor; a product that wants another namespace overrides the second argument of that definition. PSR-16 is `new Psr16Cache($pool)` over it, and there is no hand-written PSR-16 class.
23. **Backend.** At the first operation the adapter reads `wp_using_ext_object_cache()` and keeps the answer for its life. With a persistent object cache it uses `wp_cache_get`, `wp_cache_set` and `wp_cache_delete` in group `$group`. Without one it uses `get_transient`, `set_transient` and `delete_transient` with names `<group>_<id>`. `wp_cache_*` alone is never used without a drop-in, because it lives for one request.
24. **Versioning.** The constructor calls `enableVersioning()` (`AbstractAdapterTrait.php:276`), so `clear()` bumps the namespace version on both backends and old entries are never read again. `doClear($namespace)` then collects garbage only: on the transient backend it deletes the options rows of the cleared namespace with one prepared query (`$wpdb->esc_like()` on the prefix, both `_transient_` and `_transient_timeout_` rows); on the object cache backend it returns `true` and the entries expire by their TTL. It never calls `wp_cache_flush_group()` or `wp_cache_flush()`, which would clear other namespaces or other plugins.
25. **TTL is per item.** `doSave()` passes `$lifetime` as the expiry of `wp_cache_set()` and of `set_transient()`. On the transient backend a lifetime of 0 would make `set_transient()` autoload the row (`option.php:1549`), so it is written with `$noExpiryTransientLifetime` instead (30 days by default). On the object cache backend 0 means no expiry.
26. **Keys.** `maxIdLength` is `172 - strlen($group) - 1` on the transient backend (the 172-character transient limit, `option.php:1503`) and 250 on the object cache backend (the Memcached key limit), so a longer id is hashed by the parent (`AbstractAdapterTrait.php:376-388`). A value is stored wrapped in a one-element array, so a stored `false` is not confused with a miss (`get_transient()` returns `false` for a miss).
27. The adapter holds no state shared with another instance. Two adapters with different groups never read each other's entries, and two with the same group and different namespaces do not either.
28. `WpObjectCacheAdapter` runs `CacheAdapterConformanceTestCase` (FW-024) on both backends, including the `createMisconfigured()` clause for an empty group. `persistsAcrossInstances()` is true on both.

### Translation: `WpTranslator`

29. `Middag\WordPress\Translation\WpTranslator` (`final readonly`, `@api`, bound by `WpBootstrap::configure()`) implements `Symfony\Contracts\Translation\TranslatorInterface` and `Middag\Framework\Translation\TranslationProbeInterface`:

    ```php
    public function __construct(HostComponentContextInterface $component, ?string $textDomain = null, array $extraDomains = []);
    public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string;
    public function getLocale(): string;
    public function has(string $id, ?string $domain = null, ?string $locale = null): bool;
    ```

    `$textDomain` defaults to `$component->componentName()`, the plugin slug, which is WordPress's own convention for a text domain. There is no neutral default and no static.
30. **Domain.** A null domain, `messages` and `validators` mean the product's text domain. The text domain itself and each entry of `$extraDomains` (a list of text domains of the product's own libraries) are used as they are. Any other domain is not read: `has()` is false and `trans()` formats the id. A plugin's translator therefore never reads another plugin's catalogue.
31. `has($id, $domain, $locale)` is true when the catalogue of the text domain holds an entry for the id, asked through the public translation API only, never `translate_entry()`. When `get_translations_for_domain($textDomain)` is a `WP_Translations`, the probe is `WP_Translation_Controller::get_instance()->translate($id, '', $textDomain) !== false`, or `translate_plural([$singular, $plural], 1, '', $textDomain) !== false` for an id with a pipe (split at the first pipe), so an entry whose translation equals its source counts. Any other catalogue object (`Translations`, `MO`, `NOOP_Translations`) is asked with `translate($id)`, or `translate_plural()` with counts 1 and 2 for a pipe id, and holds the id when an answer differs from the source; there an entry whose translation equals its source reads as missing, and `trans()` gives the same text either way. It does not compare `__()` with the id.
32. `trans($id, $parameters, $domain, $locale)`: when `has()` is false, it formats the id with `Symfony\Contracts\Translation\TranslatorTrait` (pipe plural by `%count%`, literal placeholders), held in a private collaborator, and calls no WordPress translation function. The Validator passes message templates as ids and `{{ value }}` placeholders. When `has()` is true:
    - with `%count%` in `$parameters` and a pipe in the id, it calls `_n($singular, $plural, $count, $textDomain)`;
    - otherwise it calls `__($id, $textDomain)`, so the `gettext` filters of the site apply to known ids.
    A Symfony `%name%` and a Validator `{{ name }}` are replaced by `strtr()` with the stringified parameter.
33. **Locale.** With a `$locale` that differs from `determine_locale()`, the lookup runs between `switch_to_locale($locale)` and `restore_previous_locale()`, the restore in a `finally`. When `switch_to_locale()` returns `false` (the locale is not installed), `has()` is false and `trans()` formats the id: it never answers in a locale the caller did not ask for.
34. **Timing.** Until the `init` action has fired, `has()` is false and `trans()` formats the id, and neither calls `get_translations_for_domain()`, so WordPress's early-translation notice is never triggered.
35. `getLocale()` returns `determine_locale()` (`l10n.php:124`), the locale the catalogues were loaded for.
36. `WpBootstrap::configure()` binds `ViolationKeyMap` and the translator to the Validator, so a violation reaches the wire as a short dotted key in the `validators` domain and resolves as a string id of the product's text domain. `TranslatorBagInterface` is not implemented (FW-023).
37. `WpTranslator` runs `TranslatorConformanceTestCase` (FW-024).

### Plugin schema

38. **Table names.** `Middag\WordPress\Database\WpTableNames` (`final readonly`, `@api`):

    ```php
    public function __construct(\wpdb $wpdb, string $productPrefix);   // $productPrefix matches [a-z0-9_]*
    public function physical(string $logicalName): string;              // $wpdb->prefix . $productPrefix . $logicalName
    ```

    `physical()` reads `$wpdb->prefix` at each call, so it follows `switch_to_blog()`. A name that already starts with the prefix and the product prefix is returned unchanged. `WpdbSqlDialect::__construct(WpTableNames $tables)` and `WpdbConnectionAdapter` take it, and the dialect's `table()` returns `$tables->physical($logicalName)`. The schema adapter, the dialect and the repositories therefore agree on one physical name. The dialect's `quoteIdentifier()` quotes one segment, never a dotted path, as the port `SqlDialectInterface::quoteIdentifier()` states, in parity with the framework `MysqlSqlDialect`: the whole segment in backticks with an inner backtick doubled, so `a.b` becomes `` `a.b` ``. A caller that holds a dotted path quotes each segment itself, as the framework `PdoConnectionAdapter` does. A NUL byte is refused with `InvalidArgumentException`. `WpdbConnectionAdapter` never calls `$wpdb->prepare()`. It finds each positional `?` and named `:name` outside quoted strings, quoted identifiers and comments, and replaces it with an SQL literal it builds itself: an int as its digits, a finite float in its shortest exact form (locale-independent), a bool as `1` or `0`, null as `NULL`, and a string as `'` + `$wpdb->_real_escape()` + `'`. Any other value, `NAN`, `INF`, an array, an object and a `Stringable` included, is refused with `WordPressDatabaseException` before `$wpdb` is called: the port types a parameter as `mixed` and names no other scalar form. Nothing else of the SQL is rewritten, so a `%` in it, `%s`, `%1$s` and `%%` included, reaches the database as written; without parameters the SQL is sent as given. Why: `$wpdb->prepare()` takes a printf format and reads it back out of the whole string with its own regular expressions, quotes included. It unquotes `'%s'`, leaves a numbered `%1$s` unquoted, and leaves a `%s` that follows a `%` unquoted. Three rounds of fixes to the translation of `?` and `:name` into that format (a placeholder in a comment, a placeholder next to a quote, `SELECT 10%?`) each found a value reaching the database as bare SQL, so the translation was removed instead of patched once more. `_real_escape()` is public on the whole supported range (`class-wpdb.php:1271` on 7.0 and 7.1). It runs `mysqli_real_escape_string()` with the connection charset, so a multibyte trap such as `0xbf 0x27` keeps its quote inside the literal, and it swaps every `%` of the value for wpdb's placeholder-escape string. The `query` filter swaps that string back: `placeholder_escape()` adds `remove_placeholder_escape()` to it at priority 0 (`class-wpdb.php:2413`, `:2458` on 7.1). Every path of the adapter (`execute()`, `fetch()`, `fetchAll()`, `cursor()`, `find()`, `findAll()`, the transaction statements) sends its SQL through `$wpdb->query()`, `get_row()` or `get_results()`, which run that filter (`:2230`), and none reaches `mysqli` directly, so a `%` in a value reaches the database as given. A literal written next to a quote, a word character, a dot or another placeholder gets a space on that side, so `'a'?'b'` reaches the database as `'a' 'v' 'b'`, which MySQL and MariaDB read as one concatenated string, and `??` stays two literals; never after a `-`, where a space would turn `--` into a comment opener. `insert()`, `update()` and `delete()` stay on `$wpdb->insert()`, `update()` and `delete()`: the format string those build holds only the checked, backticked column names and wpdb's own `%s`, never caller text, so the class above does not reach them, and they keep wpdb's charset check of each value. A null condition in `find()` and `findAll()` is written `IS NULL`, as `$wpdb->delete()` writes it, because `= NULL` matches no row. Comments follow the MySQL and MariaDB lexer: `#` and `--` followed by whitespace, a control character or the end run to the end of the line, and `/* ... */` runs to the first `*/` or, unterminated, to the end of the SQL. A quote inside a comment therefore opens no literal, and a bound value such as `*/ OR 1=1 #` can never close a comment it was placed in. An executable comment (`/*!`, `/*!80000`, `/*M!`, any case) is refused with `WordPressDatabaseException` before `$wpdb` is called when parameters are given, because the server reads its text as SQL and a walker that skips it would bind the wrong values; without parameters it is sent as given.
39. **Reading.** The schema classes of the product (`#[Table]`, `#[Column]`, `#[Key]`, `#[Index]`, FW-017) are read by the framework's `SchemaAttributeReader` into a `SchemaBuilder`. WordPress adds no second attribute set and no second descriptor format.
40. **Rendering.** `Middag\WordPress\Database\Schema\WpSchemaSqlRenderer` (`final`, `@internal`): `render(array $descriptor, string $physicalName, string $charsetCollate): string` returns one `CREATE TABLE` statement in the form `dbDelta()` parses: one definition per line, two spaces after `PRIMARY KEY`, `KEY` and `UNIQUE KEY` for indexes, every `DEFAULT` in single quotes (`dbDelta()` compares only quoted defaults, `upgrade.php:3216-3221`), and `$wpdb->get_charset_collate()` at the end. Column types follow the type map of `MysqlSchemaBuilderAdapter`. A sequence column is the primary key; otherwise a `#[Key]` of type `primary` is. A `#[Key]` of type `foreign` is emitted as a `KEY` over its fields, never as a constraint, because `dbDelta()` does not manage foreign keys.
41. **Applying.** `Middag\WordPress\Database\Schema\WpDbDeltaSchemaBuilderAdapter` (`final`, `@api`) implements `Middag\Framework\Database\Contract\SchemaBuilderAdapterInterface`:

    ```php
    public function __construct(\wpdb $wpdb, WpTableNames $tables, SchemaBuilder $builder);
    public function createTable(array $descriptor): void;
    public function addColumn(string $tableName, array $column): void;
    public function addIndex(string $tableName, array $index): void;
    // dropTable(), dropColumn(), dropIndex(), tableExists(), columnExists(), indexExistsOnColumns() as the interface declares
    ```

    `createTable()`, `addColumn()` and `addIndex()` all go through `dbDelta()`: the adapter requires `ABSPATH . 'wp-admin/includes/upgrade.php'`, renders the full statement of the table from the `SchemaBuilder`, and runs `dbDelta($sql, false)` first. When the returned messages hold a type change (`Changed type of ...`) or a default change (`Changed default value of ...`), it throws `Middag\Framework\Exception\MiddagPersistenceException` naming the column and runs nothing, so the upgrade stays additive and never alters an existing column (FW-017). Otherwise it runs `dbDelta($sql)`. A type or default change is a step in a subclass's `onUpgrade()`. The existence checks use `SHOW TABLES LIKE`, `SHOW COLUMNS` and `SHOW INDEX` with `$wpdb->prepare()` and `$wpdb->esc_like()`; `dropTable()` and its siblings exist for a consumer's `uninstall.php`, and no upgrade path calls them.
42. **Runner.** `Middag\WordPress\Database\Schema\WpMigrationRunner` (`final`, `@api`) extends `Middag\Framework\Database\Schema\MigrationRunner`. This is its one signature, used by the container definition and by `WpSchemaUpgrader::forProduct()`:

    ```php
    public static function make(SchemaBuilder $builder, WpDbDeltaSchemaBuilderAdapter $adapter, VersionTrackerInterface $tracker): self;
    ```

43. **Version.** `Middag\WordPress\Persistence\VersionTracker::__construct(string $optionName)` stores the version with `update_option($optionName, $version, true)`, autoloaded, because `plugins_loaded` reads it on every request. The option name is `WpProductOptions::versionOption()` (`<tablePrefix>schema_version`), and an option is per site on multisite.
44. **Upgrade.** `Middag\WordPress\Database\Schema\WpSchemaUpgrader` (`final`, `@api`):

    ```php
    public function __construct(WpMigrationRunner $runner, int $targetVersion);   // $targetVersion >= 1
    /** Builds the whole chain with plain objects and no container: WpTableNames, SchemaBuilder (SchemaAttributeReader over $schemaClasses, plus WpFailureTable when failureTable is set), the adapter, VersionTracker and the runner. */
    public static function forProduct(WpProductOptions $options, array $schemaClasses): self;
    public function isBehind(): bool;     // stored version < target
    public function run(): void;          // install() when the stored version is 0, upgrade($old) when lower; then setInstalledVersion($target)
    ```

    `run()` takes a lock first (`add_option($optionName . '_lock', time(), '', false)`, a lock older than 120 seconds is replaced) and releases it in a `finally`; a request that does not get the lock returns, and the next request retries. A failure leaves the stored version unchanged, so the next request retries the idempotent step.
45. **When it runs.** One flow, two entries, both `WpSchemaUpgrader::forProduct(static::product(), static::schemaClasses())` (WP-011). `Kernel::activate()` runs it when `isBehind()`; it never boots and never reads the container, because `plugins_loaded` has already fired in the activation request and the plugin's boot did not run (`wp-admin/includes/plugin.php:673`, `:703`). `Kernel::init()` runs it at boot step 2, before the container and before any entry. That second entry covers a silent activation (`:696`), an update that adds a column, and a site of a multisite network that the activation never visited. Both entries run in system context: they read no request input (WP-008). Deactivation keeps the tables and the version.
46. **Conformance of the schema.** `Middag\WordPress\Database\Schema\Conformance\PluginSchemaConformanceTestCase` (`abstract`, `@api`; a test case owned by this package, not a piece of the FW-024 kit, which a product extends with its own schema classes) takes `abstract protected function schemaClasses(): list<class-string>`, `abstract protected function domainColumns(): array` (logical table name to the list of columns the domain's repositories read or write) and `abstract protected function productPrefix(): string`. Its `final` clauses: every table named by the domain has a schema class and declares every column the domain uses; installing on an empty database creates every table with the declared columns and keys under the name `$wpdb->prefix . productPrefix() . name`; a second `dbDelta($sql, false)` returns no message (the SQL is in the form `dbDelta()` parses); a column added to a descriptor is added by `run()`; a changed type is refused with the column named; two prefixes on one database do not touch each other's tables. The library runs it on a fixture domain, and each product extends it with its own schema classes.

## Symfony reference

Versions: the 7.4 trees and the 8.1.12/8.1.13 trees of `vendor-check` (the framework checkout's own v8.1.5 tree has other line numbers and is not cited). 7.4 line: `symfony/mailer`, `symfony/mime`, `symfony/translation` v7.4.24, `symfony/http-client` and `symfony/cache` v7.4.25, `symfony/http-client-contracts` and `symfony/translation-contracts` v3.8.1. 8.1 line: `symfony/mailer`, `symfony/mime`, `symfony/translation` v8.1.12, `symfony/http-client` and `symfony/cache` v8.1.13, `symfony/http-client-contracts` and `symfony/translation-contracts` v3.8.1. Paths are relative to each package root; `symfony/http-foundation` is v7.4 and v8.1 of the same trees.

| Behaviour used | Package path | 7.4 | 8.1 |
|---|---|---|---|
| `AbstractTransport::send()` dispatches `MessageEvent`, `FailedMessageEvent`, `SentMessageEvent`; `doSend()` | mailer `Transport/AbstractTransport.php` | :61, :74, :92, :98, :106 | :61, :74, :92, :98, :106 |
| `Envelope::create()` refuses a bare `RawMessage` | mailer `Envelope.php` | :36-41 | :36-41 |
| Envelope recipients derived from To, Cc, Bcc headers | mailer `DelayedEnvelope.php` | :60, :69 | :60, :69 |
| `SentMessage::getOriginalMessage()`, `getEnvelope()` | mailer `SentMessage.php` | :56, :61 | :56, :61 |
| `Email::getTo()`, `getCc()`, `getBcc()`, `getAttachments()` | mime `Email.php` | :181, :205, :229, :377 | :181, :205, :229, :377 |
| `Email::text()`, `html()`, `getTextBody()`, `getHtmlBody()` | mime `Email.php` | :270, :301, :286, :317 | :270, :301, :286, :317 |
| `embed()` and `embedFromPath()` add an inline `DataPart` | mime `Email.php` | :350, :358 | :350, :358 |
| `DataPart::asInline()`; `TextPart::getDisposition()`, `bodyToString()` | mime `Part/DataPart.php`, `Part/TextPart.php` | :58; :100, :146 | :55; :97, :143 |
| `Headers::all()` | mime `Header/Headers.php` | :193 | :193 |
| `NoPrivateNetworkHttpClient`: class, host check and `resolve` pin, `primary_ip` check | http-client `NoPrivateNetworkHttpClient.php` | :34, :231, :115-120 | :30, :148-153, :112-118 |
| Redirect loop: inline in the class on 7.4, in an `@internal` trait on 8.1 | same; http-client `Internal/FollowRedirectsTrait.php` | :126-195 | trait :23-25, :36, :113 |
| `AsyncContext::replaceRequest()`, `AsyncDecoratorTrait` | http-client `Response/AsyncContext.php`, `AsyncDecoratorTrait.php` | :167; :24 | :167; :24 |
| `HttpClientInterface::request()`, option `resolve` | http-client-contracts `HttpClientInterface.php` | :113, :66 | :113, :66 |
| `resolve` option normalised | http-client `HttpClientTrait.php` | :224 | :225 |
| `TransportException` implements `TransportExceptionInterface` | http-client `Exception/TransportException.php`; http-client-contracts `Exception/TransportExceptionInterface.php` | :19; :19 | :19; :19 |
| `MockHttpClient` | http-client `MockHttpClient.php` | :27 | :27 |
| `IpUtils::PRIVATE_SUBNETS` (includes 169.254.0.0/16, `::1`, `fc00::/7`, `fe80::/10`), `isPrivateIp()` | http-foundation `IpUtils.php` | :28, :303 | :28, :300 |
| `AbstractAdapter`, protected constructor, namespace length rule | cache `Adapter/AbstractAdapter.php` | :27, :39, :55 | :27, :39, :55 |
| `doFetch`, `doHave`, `doClear`, `doDelete`, `doSave`; `@internal` trait; `maxIdLength` | cache `Traits/AbstractAdapterTrait.php` | :56-87, :49 | :56-87, :49 |
| `enableVersioning()`, `clear()` with versioning, `getId()` hashing | same | :276, :106, :337, :376-388 | :276, :106, :337, :376-388 |
| `Psr16Cache`, `ProxyAdapter` | cache `Psr16Cache.php`, `Adapter/ProxyAdapter.php` | :28; :27 | :28; :27 |
| `TranslatorInterface::trans()`, `getLocale()` | translation-contracts `TranslatorInterface.php` | :64, :69 | :64, :69 |
| `TranslatorTrait::trans()`, `getLocale()` | translation-contracts `TranslatorTrait.php` | :38, :33 | :38, :33 |
| `MessageCatalogue::has()` | translation `MessageCatalogue.php` | :86 | :86 |

WordPress host facts, 6.9.4 (paths under the WordPress root):

| Fact | File | Line |
|---|---|---|
| `wp_mail()` signature with `$embeds` (since 6.9); `wp_mail` and `pre_wp_mail` filters | `wp-includes/pluggable.php` | :189, :176; :208, :231 |
| `From` header parsing: name up to the first `<`, every `"` stripped | same | :330-341 |
| Header parsing (`cc`, `bcc`, `reply-to`, other headers); `AltBody` reset; `setFrom(..., false)`; custom headers; attachments skipped on exception | same | :365-373; :389; :447; :542-552; :555-563 |
| `phpmailer_init`; `wp_mail_failed` and `false` return | same | :619; :453, :661-663 |
| `wp_http_validate_url()`: checks, `gethostbyname()`, `http_request_host_is_external`, `http_allowed_safe_ports`, same-host exemption | `wp-includes/http.php` | :563-585; :595; :618; :643; :588, :591 |
| `_wp_http_get_object()` | same | :20 |
| `wp_remote_request()`, `wp_safe_remote_request()` | same | :166; :52 |
| `reject_unsafe_urls` default and use; `block_request()` call and definition; `WP_HTTP_BLOCK_EXTERNAL`, `WP_ACCESSIBLE_HOSTS`; `https_ssl_verify`; CA bundle; timeout; redirects | `wp-includes/class-wp-http.php` | :221, :284-285; :301, :894; :896, :921; :397; :229; :181; :191 |
| Proxy constants and `send_through_proxy()` | `wp-includes/class-wp-http-proxy.php` | :22-26, :57-58; :171 |
| `wp_using_ext_object_cache()` | `wp-includes/load.php` | :810 |
| `wp_cache_set()`, `wp_cache_get()`, `wp_cache_delete()`, `wp_cache_flush_group()`, `wp_cache_supports()` | `wp-includes/cache.php` | :108, :151, :190, :298, :314 |
| `set_transient()` through `wp_cache_set()` with a drop-in, options otherwise, autoload without expiry; 172-character limit | `wp-includes/option.php` | :1541-1552, :1549; :1503 |
| `switch_to_locale()`, `restore_previous_locale()`; locale not available; domain reload | `wp-includes/l10n.php`, `wp-includes/class-wp-locale-switcher.php` | :1835, :1876; :75-83; :245-265 |
| `determine_locale()`; early-translation notice; `get_translations_for_domain()` | `wp-includes/l10n.php` | :124; :1380-1387; :1417-1430 |
| `Translations::translate()`, `translate_plural()`; `NOOP_Translations::translate()`, `translate_plural()` | `wp-includes/pomo/translations.php` | :147, :198; :494, :532 |
| `WP_Translations::__get()`, `translate_plural()`, `translate()` | `wp-includes/l10n/class-wp-translations.php` | :56, :116, :139 |
| `WP_Translation_Controller::translate()`, `translate_plural()` | `wp-includes/l10n/class-wp-translation-controller.php` | :263-275; :297-320 |
| `dbDelta()`; filters; messages for changed type, changed default, added column, added index; `$execute` | `wp-admin/includes/upgrade.php` | :2907; :2927, :2968; :3210, :3221, :3237, :3314; :3322-3328 |
| `activate_plugin()`; the plugin included by `plugin_sandbox_scrape()`; the `activate_{plugin}` action; silent activation | `wp-admin/includes/plugin.php` | :641; :673; :703; :696 |
| `register_activation_hook()` | `wp-includes/plugin.php` | :879 |
| `$wpdb->prefix`, `set_prefix()`, `get_charset_collate()` | `wp-includes/class-wpdb.php` | :245; :1004; :4041 |
| `switch_to_blog()` | `wp-includes/ms-blogs.php` | :500 |

## Deliberate exceptions

| Exception | Reason |
|---|---|
| The WordPress HTTP client does not fire `pre_http_request`, `http_request_args`, `http_response` or `pre_http_send_through_proxy`. | The client is Symfony's, not `WP_Http`. A client built on `WP_Http` keeps those filters but loses streaming and concurrency, and hides the destination check and the `resolve` pin behind a host API that resolves the name by itself. That option was evaluated and discarded. The two policy filters that decide a destination, `http_request_host_is_external` and `block_local_requests`, are honoured by the guard. Tests use `MockHttpClient`. |
| `https_ssl_verify` is applied once, when the client is built, with an empty URL. | The filter takes the request URL, while Symfony's options are fixed per client. A site that needs a per-host answer passes `verify_peer` or `verify_host` on the request. |
| `WpDestinationGuard` adds its own address check to `wp_http_validate_url()`. | The WordPress function resolves IPv4 only through `gethostbyname()` and does not refuse 169.254.0.0/16 or any IPv6 range (`http.php:595`, `:602-612`). The pin makes the guard's own answer the one the connection uses. |
| With a proxy for the host, DNS pinning has no effect. | The proxy resolves the name. `pin()` validates the URL, `assertConnected()` accepts the proxy's address, and the proxy must block private destinations itself (FW-023). A disagreement between the guard and the client fails closed. |
| An executable comment (`/*!`, `/*M!`) in SQL with parameters is refused, though MySQL and MariaDB run it. | The server reads its text as SQL, so neither skipping it nor walking it as SQL is safe for every version prefix; refusing fails closed. A hint that needs it goes in SQL without parameters or as an optimizer hint (`/*+ ... */`). |
| Inline `cid:` parts are refused although WordPress 6.9 added `$embeds`. | The same `Email` must give the same result on every supported core, and an older core has no `$embeds`. A refusal is better than a silent drop. |
| A `Sender` or envelope sender that differs from From is refused. | `wp_mail()` has no return-path argument. |
| An address with a quoted local part or a domain literal is refused, though RFC 5322 allows it. | `wp_mail()` splits address headers on every comma and ignores quoting, so such an address can carry a second recipient; no product mail needs one. |
| The `wp_mail`, `pre_wp_mail`, `phpmailer_init`, `wp_mail_from` and `wp_mail_from_name` filters fire, and a site's filter can change or drop what is sent. | `wp_mail()` is the seam that SMTP and delivery plugins hook; the transport is over it so they keep working. The `SentMessage` is the `Email` as composed, not as filtered. |
| A transient written without expiry expires after `$noExpiryTransientLifetime` (30 days by default). | `set_transient()` autoloads a row with no expiry (`option.php:1549`), which puts it in every request's memory. The object cache backend has no such limit and keeps 0 as no expiry. |
| During `wp_installing()` the transient backend is not persistent. | `set_transient()` goes through `wp_cache_set()` then, with no drop-in (`option.php:1541`). |
| The object cache backend's `doClear()` leaves old entries to expire. | `wp_cache_flush_group()` clears other namespaces and other plugins' entries in the group, and `wp_cache_supports('flush_group')` is the drop-in's answer. Versioning hides the old entries at once. |
| Host cache adapters extend `AbstractAdapter`, whose abstract methods live in an `@internal` trait. | The `do*` methods are the only way to write a backend (FW-023). The kit runs on both vendor lines. |
| `WpTranslator` reads only the catalogue and formats an unknown id itself. | A string that a plugin such as a string translator supplies only through `gettext` for an id the catalogue lacks is not seen; a known id still passes through the `gettext` filters. The Validator's templates are not catalogue ids, and `__()` on them would return the id and hide the miss. |
| `WpTranslator` answers only for the product's text domain and the listed extra domains. | Several plugins share one `$l10n` global; reading another plugin's domain is a cross-read. |
| A locale that is not installed gives the formatted id. | `switch_to_locale()` returns `false` (`class-wp-locale-switcher.php:81-83`), and a string in another language than the one asked for is worse than the source text. |
| A `#[Key]` of type `foreign` becomes a plain `KEY`. | `dbDelta()` does not create or alter foreign-key constraints, and WordPress core declares none. |
| An existing column is never altered by the upgrade; `dbDelta()` is asked first and the upgrade stops when it would alter. | `dbDelta()` alters a changed type and a changed default (`upgrade.php:3208-3221`); FW-017 makes the base upgrade additive. A change is an explicit forward step. |
| The version option is autoloaded. | The upgrade check runs on every request at `plugins_loaded`. |
| No schema is dropped on deactivation, and the library ships no dropper beyond the adapter's own `dropTable()`. | Deactivation is not uninstall, and FW-017 has no down step. A consumer's `uninstall.php` decides. |

## Tests that prove it

All tests live under `tests/` of `middag-io/wordpress`. The kit classes are the ones FW-023 and FW-024 ship in `Middag\Framework\...\Conformance` namespaces. Every row runs on the 7.4 and 8.1 CI jobs.

| Clause | Test (class::method) | State |
|---|---|---|
| Item 1: no class of this record reads a static, the `HostContext` slot or a default marker | tests/Architecture/NoStateInInfrastructureTest::noStaticPropertyAndNoHostContextRead | planned |
| Item 1: two products in one request each resolve their own transport, cache entries, text domain, table names and option, with no cross-read | tests/Runtime/TwoProductsInfrastructureTest::eachProductReadsOnlyItsOwnValues | planned |
| Item 2: `configure()` binds the transport, the guard, the HTTP client, the translator, the probe, `ViolationKeyMap`, `cache.app` and the schema objects from `WpProductOptions`; the container dumps | tests/Runtime/WpBootstrapInfrastructureBindingsTest::bindsTheHostPiecesFromTheProductOptions | planned |
| Item 14: the client is built by a runtime factory and no proxy or TLS option is in the dump | tests/Http/Client/WpHttpClientFactoryTest::theDumpHoldsTheCallAndNoOption | planned |
| Item 3: only the named classes call `wp_mail`, `wp_remote_*`, `wp_http_validate_url`, `wp_cache_*` and the transient functions | tests/Architecture/NoDirectHostInfrastructureCallTest::callsStayInsideTheAdapters | planned |
| Item 4: the transport is an `AbstractHostTransport`, `(string)` has no credential, the Mailer is bound over it | tests/Mail/WpMailTransportBindingTest::isAHostTransportBoundUnderTheMailer | coded |
| Items 4 and 5: a non-`Email` `RawMessage` is refused; an envelope-only recipient is refused with the address named; To, Cc and Bcc are delivered; nothing is sent on refusal | tests/Mail/WpMailTransportRecipientsTest::refusesRawMessageAndEnvelopeOnlyRecipientAndSendsNothing | coded |
| Item 6: an inline part, an unreadable or `..` attachment, two From addresses and a differing `Sender` are refused before `wp_mail()` | tests/Mail/WpMailTransportRefusalsTest::refusesInlinePartsBadAttachmentsAndForeignSender | coded |
| Item 6: a quoted local part or a domain literal in a From, To, Cc, Bcc or Reply-To address is refused before `wp_mail()`; a plain address in each is sent | tests/Mail/WpMailTransportHeadersTest::anAddressThatWpMailWouldSplitIsRefused, ::aPlainAddressInEveryHeaderIsSent | coded |
| Item 6: a header name with a character other than a letter, a digit or a hyphen (`Bcc:x`, `Cc:a@b,x`, `From:x`, `Return-Path:x`, `X:Resent-To`, `Resent-To:x`, `To:x`, a space, an underscore, a line break) is refused before `wp_mail()` | tests/Mail/WpMailTransportRefusalsTest::refusesAHeaderNameWpMailWouldSplit | coded |
| Item 6: a header value that spans lines once encoded is refused; a plain custom header goes as one `Name: value` line | tests/Mail/WpMailTransportRefusalsTest::refusesAHeaderValueThatSpansLines, ::sendsACustomHeaderOnOneLine | coded |
| Item 6 on the real `wp_mail()`: a header name with a `:` never reaches `wp_mail()`; a plain custom header is one PHPMailer custom header and adds no Cc, Bcc or From | tests/Integration/Mail/WpMailTransportHeaderNameIntegrationTest::aHeaderNameWithAColonNeverReachesWpMail, ::aPlainCustomHeaderIsOneCustomHeaderAndAddsNoRecipient | coded |
| Item 7: HTML with a text body sets `AltBody` through a one-shot `phpmailer_init` that leaves a nested mail alone and is gone after the call | tests/Mail/WpMailTransportBodyTest::carriesTheTextAlternativeAndLeavesNoHook | coded |
| Item 8: custom headers pass through, `List-Unsubscribe` survives, CR and LF are refused | tests/Mail/WpMailTransportHeadersTest::passesHeadersThroughAndRefusesInjection | coded |
| Item 8: a comma in a Reply-To, Cc or Bcc display name adds no recipient | tests/Mail/WpMailTransportHeadersTest::aCommaInADisplayNameAddsNoRecipient | coded |
| Item 8: a display name is quoted and escaped; CR, LF and NUL are refused | tests/Mail/WpMailTransportHeadersTest::aQuoteOrBackslashInADisplayNameIsEscaped, ::aLineBreakInADisplayNameIsRefused | coded |
| Item 9: a file-backed part goes by path and an in-memory part goes through a temp file that is deleted, also on failure | tests/Mail/WpMailTransportAttachmentsTest::usesPathsAndCleansTemporaryFiles | coded |
| Item 10: a `false` return throws naming the recipients and the `wp_mail_failed` message; the listener is gone afterwards | tests/Mail/WpMailTransportFailureTest::throwsWithTheCapturedWpError | coded |
| Item 11: the builder resolves plugin then theme templates, refuses a bad name, and a missing or throwing template throws, never an empty body | tests/Mail/EmailTemplateBuilderTest::buildsEmailAndThrowsOnMissingOrBrokenTemplate | coded |
| Item 11: a template name with `..` or a slash outside the pattern throws | tests/Mail/EmailTemplateBuilderTest::refusesTraversalInTemplateName | coded |
| Item 12: `EmailSender`, `EmailTemplate`, `WpMailer` and `MailSupport` do not exist | tests/Architecture/MailClassesGoneTest::theOldMailClassesDoNotExist | coded |
| Item 13: mail transport conformance | tests/Mail/WpMailTransportConformanceTest (extends `MailTransportConformanceTestCase`; every final method of the kit) | coded |
| Item 14: the client is `GuardedHttpClient` with `WpDestinationGuard`, bound as `HttpClientInterface`, and no other client class exists | tests/Http/Client/WpHttpClientBindingTest::isGuardedClientAndNothingWrapsWpHttp | planned |
| Item 15: `cafile` is the WordPress bundle; `https_ssl_verify` false turns verification off and a string becomes `cafile`; defaults are 5 and 5 | tests/Http/Client/WpHttpOptionsTest::mapsBundleVerifyFilterAndDefaults | planned |
| Item 15: mTLS options `local_cert`, `local_pk`, `passphrase` reach the transport; no `http_api_curl` action is registered | tests/Http/Client/WpHttpOptionsTest::mutualTlsUsesSymfonyOptionsOnly | planned |
| Item 16, step 1: `wp_http_validate_url()` refusals (scheme, user info, port) throw `TransportException`; `http_request_host_is_external` allows a private host | tests/Http/Client/WpDestinationGuardValidateUrlTest::refusesWhatWordPressRefusesAndHonoursTheAllowFilter | planned |
| Item 16, step 2: `WP_HTTP_BLOCK_EXTERNAL`, `WP_ACCESSIBLE_HOSTS` with a wildcard, and `block_local_requests` are honoured | tests/Http/Client/WpDestinationGuardBlockRequestTest::honoursBlockExternalAccessibleHostsAndLocalFilter | planned |
| Item 16, step 3: 169.254.169.254, `::1`, `fc00::/7` and an IPv4-mapped private address are refused, by literal and by name | tests/Http/Client/WpDestinationGuardRangesTest::refusesMetadataLoopbackAndIpv6Private | planned |
| Item 16: the checked address is pinned through `resolve` on the first request and on each redirect hop, and a second DNS answer is never used | tests/Http/Client/WpDestinationGuardPinTest::pinsTheCheckedAddressOnEveryHop | planned |
| Item 17: `assertConnected()` refuses a private `primary_ip` and keeps no state between concurrent responses | tests/Http/Client/WpDestinationGuardAssertConnectedTest::refusesPrivateConnectedIpStatelessly | planned |
| Item 18: refusal and transport failure are `TransportExceptionInterface`; 4xx and 5xx throw at `getContent()`; no `null` return | tests/Http/Client/WpHttpFailureRulesTest::followsSymfonyFailureRules | planned |
| Item 19: proxied host validates the URL only and accepts only the proxy address; a guard and client that disagree refuse the request | tests/Http/Client/WpDestinationGuardProxyTest::proxyPathValidatesUrlAndFailsClosedOnDisagreement | planned |
| Item 20: there is no option, constant or filter besides the two WordPress ones that turns the guard off | tests/Http/Client/WpDestinationGuardNoSwitchTest::hasNoOffSwitch | planned |
| Item 21: destination guard conformance | tests/Http/Client/WpHttpClientDecoratorConformanceTest (extends `HttpClientDecoratorConformanceTestCase`; every final method of the kit) | planned |
| Item 22: the adapter is an `AbstractAdapter` with a public constructor; an empty or malformed group throws and never falls back to memory; `cache.app` is bound by `WpBootstrap::configure()` over the group option | tests/Cache/WpObjectCacheAdapterConstructionTest::requiresAGroupAndIsBoundByTheConsumer | planned |
| Item 23: with a drop-in the adapter uses `wp_cache_*` in its group; without one it uses transients named `<group>_<id>`; the choice is read once | tests/Cache/WpObjectCacheAdapterBackendTest::choosesBackendOnceByExtObjectCache | coded |
| Item 24: `clear()` bumps the version on both backends; transient rows of the cleared namespace are collected; no group or global flush is called | tests/Cache/WpObjectCacheAdapterClearTest::clearsByVersionAndNeverFlushesGroup | coded |
| Item 25: TTL per item on both backends; a lifetime of 0 on the transient backend is written with the no-expiry lifetime and is not autoloaded | tests/Cache/WpObjectCacheAdapterTtlTest::honoursTtlAndKeepsZeroOutOfAutoload | coded |
| Item 26: ids over the limit are hashed; a stored `false` is a hit | tests/Cache/WpObjectCacheAdapterKeysTest::hashesLongIdsAndStoresFalse | coded |
| Item 27: two groups, and two namespaces in one group, never read each other | tests/Cache/WpObjectCacheAdapterIsolationTest::groupsAndNamespacesAreIsolated | coded |
| Item 28: cache adapter conformance on the object cache backend and on the transient backend | tests/Cache/WpObjectCacheAdapterConformanceTest, tests/Cache/WpTransientCacheAdapterConformanceTest (extend `CacheAdapterConformanceTestCase`; every final method of the kit) | planned |
| Item 29: the translator implements the Contracts interface and the probe; the text domain defaults to the component name; no static | tests/Translation/WpTranslatorBindingTest::implementsContractsAndProbeWithComponentDomain | coded |
| Item 30: null, `messages` and `validators` map to the text domain; an unlisted domain is not read | tests/Translation/WpTranslatorDomainTest::mapsDomainsAndDoesNotReadForeignOnes | coded |
| Item 31: `has()` asks the catalogue through the public API of both catalogue formats: on a `WP_Translations` through the l10n controller (an entry whose translation equals its source counts, a pipe id is a plural entry), on a legacy `Translations`/`MO` or `NOOP_Translations` by comparing `translate()` with the source; no `translate_entry()` | tests/Integration/Translation/WpTranslatorIntegrationTest::translatesThroughTheLoadedTextDomain, ::pluralFormsFollowTheDomainRules, ::aLegacyMoCatalogueIsProbedToo (real WordPress); tests/Translation/WpTranslatorProbeTest (stubs with the WordPress surface of each format) | coded |
| Item 32: an unknown id is formatted by `TranslatorTrait` and no WordPress translation function is called; a known id goes through `__()` or `_n()` with the `gettext` filters | tests/Translation/WpTranslatorTransTest::formatsUnknownIdsAndTranslatesKnownOnes | coded |
| Item 32: `%name%` and `{{ name }}` are replaced and `%count%` selects the plural | tests/Translation/WpTranslatorParametersTest::replacesPlaceholdersAndSelectsPlural | coded |
| Item 33: a locale switches and restores, also when the lookup throws; an uninstalled locale gives the formatted id | tests/Translation/WpTranslatorLocaleTest::switchesAndRestoresAndRefusesUnavailableLocale | coded |
| Item 34: before `init`, `has()` is false and `get_translations_for_domain()` is not called | tests/Translation/WpTranslatorTimingTest::doesNotTouchCataloguesBeforeInit | coded |
| Item 35: `getLocale()` is `determine_locale()` | tests/Translation/WpTranslatorLocaleTest::getLocaleIsDetermineLocale | coded |
| Item 36: the Validator uses the bound translator, `ViolationKeyMap` keys resolve as ids of the text domain, and the translator is not a `TranslatorBagInterface` | tests/Translation/WpViolationKeyBindingTest::keysResolveInTheProductTextDomain | coded |
| Item 37: translator conformance | tests/Translation/WpTranslatorConformanceTest (extends `TranslatorConformanceTestCase`; every final method of the kit). The existing coded `tests/Translation/WpTranslatorTest` stays the unit test of the class and is extended in place with the methods of items 29 to 36 that cover `get()` and `has()` | coded |
| Item 38: `physical()` is prefix + product prefix + name, follows `switch_to_blog()`, is idempotent, and the dialect and the connection adapter use it | tests/Database/WpTableNamesTest::buildsPhysicalNamesAndFollowsSwitchToBlog | coded |
| Item 38: `WpdbSqlDialect::quoteIdentifier()` quotes one segment, in parity with the framework `MysqlSqlDialect`: backticks, an inner backtick doubled, a dotted name quoted as one segment, a NUL byte refused with `InvalidArgumentException` | tests/Database/WpdbSqlDialectTest::quoteIdentifierWrapsAPlainNameInBackticks, ::quoteIdentifierQuotesADottedNameAsOneSegment, ::quoteIdentifierDoublesAnInnerBacktick, ::quoteIdentifierKeepsUnicodeAsIs, ::quoteIdentifierRefusesANulByte | coded |
| Item 38: the table and every record or condition key are untrusted, as the framework port states from rc.12: a name that is not a bare identifier, a backtick breakout such as ``x` = 1; DROP TABLE y; --`` included, is refused before `$wpdb` is called in `insert()`, `update()`, `delete()`, `find()` and `findAll()`, and by `upsertClause()` in either column list; a checked name is quoted through `quoteIdentifier()` in the SQL `find()` and `findAll()` write (`$wpdb` backticks it in the other three), so a reserved word such as `order` is a usable table or column | tests/Database/WpdbIdentifierValidationTest::refusesBeforeWpdbIsCalled, ::aCheckedNameIsQuotedInTheSqlTheAdapterWrites, tests/Database/WpdbSqlDialectTest::upsertClauseRefusesABacktickBreakoutInEitherList | coded |
| Item 38: `$wpdb->prepare()` is never called; a `%` in a quoted identifier, a string literal, a comment or bare SQL (`%s`, `%1$s`, `%%`, `` `a%1$s` ``, `` `a%%` ``) reaches the database as written and the parameter stays one quoted literal, with named and positional parameters; without parameters the SQL is sent as given | tests/Database/WpdbConnectionAdapterTest::aPercentInAQuotedIdentifierReachesTheDatabaseAsWrittenAndTheValueStaysQuoted, ::aPercentInALiteralOrInBareSqlIsNotReadAsAPlaceholder, ::withoutParamsTheSqlIsSentAsGiven, tests/Database/WpdbInlineLiteralTest::printfFormsInTheSqlReachTheDatabaseAsWritten; tests/Integration/Database/WpdbConnectionAdapterIntegrationTest::aPercentInAQuotedIdentifierOrALiteralReachesTheDatabaseAsWritten | coded |
| Item 38: a comment (`#`, `-- `, `/* */`, unterminated `/*`, an optimizer hint) is opaque: a `?` or `:name` inside it is not bound and the ones after it are, a quote inside it opens no literal, a `%` inside it is sent as written, and `--` without whitespace after it is not a comment; `*/ OR 1=1 #` bound after a comment returns no row; an executable comment (`/*!`, `/*M!`) with parameters is refused before `$wpdb` is called and sent as given without | tests/Database/WpdbCommentPlaceholderTest::aPlaceholderInsideACommentIsNotBoundAndOnesAfterItAre, ::twoDashesWithoutWhitespaceAreNotAComment, ::aCommentMarkerInsideAQuotedRunIsPartOfTheLiteral, ::anExecutableCommentIsRefusedWithParams, ::anExecutableCommentWithoutParamsIsSentAsGiven; tests/Integration/Database/WpdbConnectionAdapterIntegrationTest::aValueCannotCloseACommentItWasNeverBoundIn, ::aQuoteInALineCommentDoesNotShiftTheBindingsAfterIt, ::anExecutableCommentIsRefusedBeforeTheDatabaseIsCalled | coded |
| Item 38: a literal next to a `'` or `"` is written with a space on that side, so the two never merge into one quoted run: `'a'?'b'`, `'a':x'b'`, `''?''`, `"a"?"b"`, `'%'?'%'`, `10%?` and `10%:x` with `,USER() AS injected,` bound give one literal and one column; comment markers (`--`, `/*`, `#`) and escaped quotes (`\'`, `''`) inside a literal do not shift the bindings after them | tests/Database/WpdbQuoteAdjacentPlaceholderTest::theValueIsBoundAsOneLiteral; tests/Integration/Database/WpdbConnectionAdapterIntegrationTest::aPlaceholderBetweenTwoLiteralsStaysOneBoundValue, ::commentMarkersAndEscapedQuotesInsideALiteralDoNotShiftTheBindings | coded |
| Item 38: each value is inlined as its own SQL literal: `NULL`, `1`/`0`, an int, a finite float in its shortest exact form whatever the locale, a string through `$wpdb->_real_escape()` in quotes (quote, backslash, NUL, newline, Ctrl-Z escaped); `NAN`, `INF`, `-INF`, an array, an object and a `Stringable` are refused with `WordPressDatabaseException` before `$wpdb` is called | tests/Database/WpdbInlineLiteralTest::eachTypeIsWrittenAsItsSqlLiteral, ::aFloatLiteralDoesNotFollowTheLocale, ::aValueWithNoSqlLiteralIsRefusedBeforeWpdbIsCalled; tests/Integration/Database/WpdbConnectionAdapterIntegrationTest::scalarLiteralsReachTheDatabaseWithTheirType | coded |
| Item 38: a `%` in a value (`100% %s %1$s %% %d`) is hidden by `_real_escape()` and restored by the `query` filter on every path (`execute()`, `fetch()`, `fetchAll()`, `find()`, `findAll()`, `cursor()`, and `insert()`/`update()` through wpdb), so it round-trips exactly on MySQL and MariaDB; a value holding the placeholder-escape text stays inside its literal | tests/Database/WpdbInlineLiteralTest::everyExecutionPathRestoresThePercentSignsOfAValue, ::aValueHoldingThePlaceholderEscapeTextStaysOneLiteral; tests/Integration/Database/WpdbConnectionAdapterIntegrationTest::aPercentInAValueOrInTheSqlRoundTripsExactly | coded |
| Item 38: a `LIKE` pattern is bound as given, `%` and `_` stay wildcards and an `esc_like()`d value matches literally | tests/Database/WpdbInlineLiteralTest::aLikePatternIsBoundAsGivenWithOrWithoutEscLike; tests/Integration/Database/WpdbConnectionAdapterIntegrationTest::aLikePatternMatchesWithOrWithoutEscLike | coded |
| Item 38: `??` and `:a:b` stay two literals, a literal next to a word or a dot gets a space, and none is written after a `-` (`5--?` is `5--1`, never a `-- ` comment) | tests/Database/WpdbInlineLiteralTest::twoPlaceholdersBackToBackStayTwoLiterals, ::aLiteralIsKeptApartFromAWordButNeverAfterADash, tests/Database/WpdbCommentPlaceholderTest::twoDashesWithoutWhitespaceAreNotAComment; tests/Integration/Database/WpdbConnectionAdapterIntegrationTest::scalarLiteralsReachTheDatabaseWithTheirType | coded |
| Item 38: on a real database the payloads `',USER() AS injected,'`, `1 OR 1=1`, `3 AS v, USER() AS injected, 1`, `\' OR 1=1 #`, `%s` and `%1$s,USER()` bound after `SELECT`, between two literals, back to back, after `'%'` and after `10%` never change the result shape; the `0xbf 0x27` trap stays inside the literal on utf8mb4 (`¿'` round-trips, a lone `0xbf` is refused by wpdb as invalid data) | tests/Integration/Database/WpdbConnectionAdapterIntegrationTest::anInjectionPayloadNeverChangesTheResultShape, ::aMultibyteTrapStaysInsideTheLiteral; tests/Database/WpdbInlineLiteralTest::eachTypeIsWrittenAsItsSqlLiteral | coded |
| Item 38: a null condition in `find()` and `findAll()` is written `IS NULL` | tests/Database/WpdbConnectionAdapterTest::findWritesANullConditionAsIsNull | coded |
| Item 39: the schema is read by `SchemaAttributeReader` and no WordPress attribute exists | tests/Database/Schema/WpSchemaReadsFrameworkAttributesTest::usesTheFrameworkReaderOnly | coded |
| Item 40: the renderer emits the `dbDelta()` form, quotes every default, maps types as `MysqlSchemaBuilderAdapter` does, and turns a foreign key into a `KEY` | tests/Database/Schema/WpSchemaSqlRendererTest::rendersDbDeltaFormAndTypeMap | coded |
| Item 41: `createTable()`, `addColumn()` and `addIndex()` go through `dbDelta()`; a changed type or default throws naming the column and runs nothing | tests/Database/Schema/WpDbDeltaSchemaBuilderAdapterTest::appliesAdditivelyAndRefusesAlteration | coded |
| Item 41: the existence checks run prepared queries and `upgrade.php` is required on a front request | tests/Database/Schema/WpDbDeltaSchemaBuilderAdapterTest::checksExistenceAndLoadsUpgradeFile | coded |
| Item 42: the runner installs idempotently and upgrades additively | tests/Database/Schema/WpMigrationRunnerTest::installsAndUpgradesThroughTheAdapter | coded |
| Item 43: the tracker stores an autoloaded integer, per site; version tracker conformance | tests/Persistence/WpVersionTrackerConformanceTest (extends `VersionTrackerConformanceTestCase`; every final method of the kit) | planned |
| Item 43: `setVersion()` writes with autoload on | tests/Persistence/VersionTrackerTest::storesTheVersionAutoloaded | coded |
| Item 44: `run()` installs at 0, upgrades when lower, sets the version last, takes and releases the lock, and a failure leaves the version unchanged; `forProduct()` builds the chain with no container | tests/Database/Schema/WpSchemaUpgraderTest::runsOnceUnderALockAndKeepsVersionOnFailure, ::forProductNeedsNoContainer | coded |
| Item 45: the activation callback builds the upgrader without the container and works in a request where `plugins_loaded` has fired; `plugins_loaded` covers silent activation and an unvisited site | tests/Runtime/SchemaUpgradeTimingTest::activationNeedsNoContainerAndPluginsLoadedCatchesUp | planned |
| Item 45: the upgrade reads no request input | tests/Runtime/SchemaUpgradeTimingTest::upgradeReadsNoRequestInput | planned |
| Item 46: the schema against the domain on a real database | tests/Database/Schema/Conformance/FixtureDomainSchemaTest (extends `PluginSchemaConformanceTestCase`) | planned |
| Item 46: the kit fails against a schema that misses a domain column | tests/Database/Schema/Conformance/PluginSchemaKitDetectsViolationsTest::failsOnMissingDomainColumn | planned |
| `GuardedHttpClient` with `WpDestinationGuard` is reviewed against each vendor major | tests/Http/Client/ReviewedVendorMajorTest (FW-023) | planned |

## Consumer impact

**WordPress products (plugins built on this library)**

- Pass the product's cache group, text domain, table prefix and schema version in `WpProductOptions`; `configure()` binds `cache.app`, the translator and the schema objects from them, and `Kernel::activate()` and `Kernel::init()` run the upgrader (WP-011).
- Declare the schema classes with the framework attributes and list them in `schemaClasses()`.
- Replace `EmailSender`, `EmailTemplate`, `WpMailer` and `MailSupport` calls by `EmailTemplateBuilder::build()` and `MailerInterface::send()`; the sender is the `From` header, and a bulk send is a loop. Inline images are refused; attach the file or link it.
- Replace `HttpClient` and `HttpResponse` (certificate arguments `certPath`, `certPassword`, `keyPath` become `local_cert`, `passphrase`, `local_pk`) by `HttpClientInterface`, and test with `MockHttpClient`. A site that calls an internal service allows the host through `http_request_host_is_external`.
- Replace `CacheSupportPsr16` by `Psr16Cache` over `cache.app`, and `WpTranslator::get()` by `trans()` with `has()` from the probe.
- Move any plugin tables into schema classes; a type change is a forward step in a `MigrationRunner` subclass's `onUpgrade()`.
- A site that loads two plugins on this library needs nothing more: each plugin's objects are its own (FW-016).

**WordPress boilerplate**

- Ships a product kernel with `WpProductOptions`, a `templates/emails/` folder with a template and its `plain/` text version, a `db/schema` folder with one schema class listed in `schemaClasses()`, and an `uninstall.php` that drops the plugin's tables.
- Its examples type-hint Symfony contracts only, and its tests extend `PluginSchemaConformanceTestCase`.

**Demo's WordPress shell**

- Sends mail through `WpMailTransport` and shows it in the shared Mailpit through the dev site's `phpmailer_init` hook, with no code of its own in the shell.
- Its HTTP call goes through the guarded client and its tests use `MockHttpClient`.
- Its tables come from the demo's schema classes, installed by the upgrader on activation, so the same `domain/` code that runs on the standalone and Moodle targets finds its tables under `$wpdb->prefix` plus the demo's prefix.
