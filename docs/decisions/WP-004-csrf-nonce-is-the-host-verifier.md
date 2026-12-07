---
title: 'CSRF on WordPress: the nonce is the host verifier'
status: accepted
date: 2026-12-04
last-updated: 2026-12-06
lang: en
domains: [wordpress, security, http]
deciders: [leadership]
decision: 'The WordPress nonce is the CSRF token behind the framework gate: WpNonceVerifier extends the framework verifier, uses wp_rest as the action on REST and the route token id (namespaced by the component) on admin and front pages, applies to every unsafe method on every surface by default, and does not apply to a REST request whose non-cookie credential WordPress validated.'
related: ["middag-php-framework:FW-020", "middag-php-framework:FW-021", "middag-php-framework:FW-022", "middag-php-framework:FW-024", "middag-php-moodle:MDL-022", "middag-php-moodle:MDL-024", WP-001, WP-007, WP-008]
enforced_by:
  mdgstan: []
  docs: []
---

# WP-004: CSRF on WordPress: the nonce is the host verifier

## Context

Cross-site request forgery protection on WordPress is spread over four pieces that agree on nothing but the word "nonce".

- **Two checks on admin pages.** `AdminRouteRegistrar::passesCsrf()` verifies a nonce before the kernel runs (`src/Admin/AdminRouteRegistrar.php:305-332`), and `WpHttpKernel::applyPlatformAuth()` verifies the `#[Nonce]` attribute again (`src/Http/WpHttpKernel.php:101-116`). Both read the superglobals (`:126`, `src/Http/Security/CsrfGuard.php:145`, `:148`), and each has its own path rules for the attribute (`src/Http/NonceDeclaration.php`, `src/Http/ControllerMethodOrigin.php`).
- **One action for every route of a plugin.** `CsrfGuard::nonceAction()` returns `$component . '_inertia'` (`src/Http/Security/CsrfGuard.php:67`), and the Inertia adapter shares that nonce as the prop `csrf_token` (`src/Http/Inertia/InertiaAdapter.php:161-163`, `:207-208`). A nonce for one route is valid for every route of the component.
- **No check on REST and on public routes.** The only REST check is WordPress core's, and it runs only when the caller authenticated with a cookie: `rest_cookie_check_errors()` (`wp-includes/rest-api.php:1109-1150`) is skipped when a non-cookie credential logged the user in (`:1120`), and a plugin can unhook it. `PublicRouteRegistrar` has no nonce check at all (`src/Http/Routing/PublicRouteRegistrar.php:119-128`).
- **A parallel attribute.** `#[Nonce('action', param: '_wpnonce', require: true)]` (`src/Security/Attribute/Nonce.php:49-57`) is the WordPress counterpart of the Moodle sesskey attribute. The framework has one attribute for every host, `#[Csrf(id: ..., disabled: ...)]`, and one gate that reads it (`middag-php-framework:FW-021`).

The framework fixes the shape. CSRF is part of the access gate and is active whenever an authenticator or a session is bound; the gate calls a verifier port, `CsrfTokenVerifierInterface`, with the route's token id; a host extends `AbstractCsrfTokenVerifier` with its own token (`middag-php-framework:FW-020`, `middag-php-framework:FW-021`). The Moodle adapter does this with the sesskey, which is one value per session (`middag-php-moodle:MDL-022`, `middag-php-moodle:MDL-024`). The WordPress nonce differs: it takes an action, so the route's token id can be honoured.

What WordPress's nonce is, and is not, matters for the design (`wp-includes/pluggable.php:2468-2545`). It is the first ten hexadecimal characters of the end of an HMAC over a time tick, the action, the user id and the session token of the `logged_in` cookie (`wp-includes/user.php:3631`). It is valid for 12 to 24 hours (`wp_nonce_tick()`, `pluggable.php:2438`), it is not single-use, and it is not masked. A logged-out visitor has user id 0 and an empty token, so the nonce of every anonymous visitor for one action is the same value.

Rejected alternatives:

| Alternative | Why not |
|---|---|
| A Symfony `CsrfTokenManager` stored in a session | WordPress has no PHP session, and the framework fixes that a host verifier is a port (`middag-php-framework:FW-021`). The nonce is the token every WordPress client library already handles. |
| One action per component | A token for any route would unlock every route of the plugin, and the framework's route token id would have no effect. |
| The bare route token id as the action | The default id `middag` is the same for every plugin, so a nonce of one plugin would validate in another plugin in the same request. |
| `check_admin_referer()` and `check_ajax_referer()` | Both end the request with `wp_die()` on failure (`pluggable.php:1368`, `:1413`), so the gate could not choose the 403 body. |

## Decision

1. **`Middag\WordPress\Security\WpNonceVerifier` is `final`, `@api`.** It extends `Middag\Framework\Http\Security\AbstractCsrfTokenVerifier` and is bound as `CsrfTokenVerifierInterface` by `WpBootstrap::configure()` (`WP-008`). `AbstractCsrfTokenVerifier::isRequestValid()` is the framework's: a request is safe only when `isMethodSafe()` and `getRealMethod()` are both safe, then, when the host session reports no session, the `statelessRequestIsValid()` hook answers, before the same-origin check for a request with no ambient credential and after it for one with HTTP Basic or a credential the server fills in, then any candidate that validates makes the request valid (amendment of 2026-12-07). The method is `final`, and the verifier does not override it: it supplies the token and answers the hook.

   ```php
   public function __construct(HostComponentContextInterface $component, WpAuthenticator $authenticator);
   // isRequestValid(Request $request, string $tokenId): bool is the framework's, final
   public function getToken(Request $request, string $tokenId): string;
   public function actionFor(Request $request, string $tokenId): string;
   public function actionUrl(string $url, string $tokenId): string;   // wp_nonce_url() with <componentName>:<tokenId>, for a GET action link (WP-008 rule 25)
   protected function candidates(Request $request): array;
   protected function isTokenValid(Request $request, string $tokenId, string $value): bool;
   protected function statelessRequestIsValid(Request $request, string $tokenId): ?bool;   // true when the authenticator says stateless, else null
   ```

2. **CSRF is on by default, for every unsafe method, on every surface.** Admin pages, front pages, public routes, REST routes and the callbacks that enter the kernel are checked in `AccessGate::decide()`, after login and capability, so an anonymous caller gets the login answer and never a CSRF answer. No registrar, controller base or attribute carries a nonce check of its own. A state change on a safe method is the consumer's responsibility: GET, HEAD, OPTIONS and the other safe methods are never checked.
3. **The nonce action.** `actionFor()` returns `'wp_rest'` for a request whose `WpRequestFactory::SURFACE_ATTRIBUTE` is `rest`, and `<componentName>:<tokenId>` for every other request. `getToken()` creates the nonce with `SecuritySupport::createNonce($action)` and `isTokenValid()` verifies with `SecuritySupport::verifyNonce($value, $action)`, the adapter's seam over `wp_create_nonce()` and `wp_verify_nonce()` (`src/Support/SecuritySupport.php:36`, `:54`). No other class under `src/` calls a nonce function, and `check_admin_referer()` and `check_ajax_referer()` are never called.
4. **On pages the route's token id is the nonce action.** The default id is the plugin's own, from `middag-io/framework` 2.0.0-rc.15: the component name in lower case with every character outside `[a-z0-9_]` turned into `_`, so a route with no declaration of plugin `acme-shop` checks `acme-shop:acme_shop` (amendment of 2026-12-07). A request that matches no admin route checks the same default id, so it answers as a route of another page does. `#[Csrf(id: 'delete_order')]` makes the route check `<componentName>:delete_order`. The client gets the default token as the shared prop `csrfToken` (`middag-php-framework:FW-021`); a route with its own id shares its token from `WpNonceVerifier::getToken()` in the action. A nonce of one plugin is never valid in another plugin, because the action differs and `wp_verify_nonce()` hashes the action.
5. **On REST the token is `wp_rest`**, whatever id the route declares. `wp_rest` is the action that WordPress core verifies for a cookie-authenticated request (`wp-includes/rest-api.php:1141`) and the one every REST client already holds: WordPress core sends a fresh one in the `X-WP-Nonce` response header (`:1149`). The gate checks it again after core, so the protection does not depend on core's filter staying hooked.
6. **Candidates.** `candidates()` returns, in order and without empty values: the header `X-WP-Nonce`, `_wpnonce` from the payload, `_wpnonce` from the query, then the framework's `X-CSRF-Token`, `X-XSRF-TOKEN` and `_token`. The first three are the sources that `rest_cookie_check_errors()` reads (`wp-includes/rest-api.php:1127-1132`).
7. **A stateless request is not subject to CSRF; the capability still applies.** Only the authenticator says which request is stateless: `WpAuthenticator::isStateless(Request $request): bool` (`@internal`, `WP-008` rule 7). It is true only for a REST call on which WordPress validated a non-cookie credential (an application password, or a bearer token that the plugin's `bearerTokenCheck` confirms), with no WordPress login cookie and no method override on a physical safe method (`?_method=` or `X-HTTP-Method-Override` on a GET or HEAD, which a link of another site can make a browser send with no `Origin`), and never for an admin or front request or an anonymous caller. The verdict is computed once per process from WordPress's state and the physical request, and answered for every `Request` that `WpRequestFactory` built from that physical request (the permission callback, the kernel's listener, a batch item and a REST sub-request get the same answer); it is never read from the `Request` object, an attribute, a header or a candidate, so no value the client chooses decides it. A forged cross-site request rides the victim's ambient credentials (cookies, server Basic, an SSO cookie), so it is never stateless.
   `isRequestValid()` is the framework's and `final`. The verifier answers the stateless case through the framework's `statelessRequestIsValid()` hook, which returns `true` for a request the authenticator calls stateless and `null` for every other request, which the framework method then decides unchanged. The framework calls the hook only when the host session reports no cookie-authenticated session (WP-013), after the same-origin check when the request carries HTTP Basic or a credential the server fills in, and before it otherwise (amendment of 2026-12-07): an application password, which is HTTP Basic, whose `Sec-Fetch-Site`, `Origin` or `Referer` names another origin is refused like any other request, one that sends none of them (a client that is not a browser) reaches the hook, and a confirmed bearer token is accepted from any origin. `WpBootstrap::configure()` wires `WpSessionStorage` (WP-013) as that storage, and it reports no session for a request the authenticator calls stateless, so a write by an application password, or by a bearer token the plugin's `bearerTokenCheck` confirms, that sends no login cookie and no `X-WP-Nonce` is accepted on the capability alone. On WordPress the session report is not a second, independent guard: `WpSessionStorage::hostSessionActive()` also reports no session when no main request has been pushed yet (the REST permission callback runs before the kernel pushes one) and for a logged-in user whose session token WordPress does not know (every application-password user), so the framework asks the hook for those writes, a login-cookie write included. The authenticator's verdict is the only guard: the hook answers `true` only when `isStateless()` is true, and `null` otherwise, which leaves the request to the nonce. A login cookie keeps the request cookie-based whatever `Authorization` header comes with it, and the plugin's own session cookie is no login cookie and neither opens a session nor changes the verdict. A container whose verifier has no host session storage never reaches the hook, so every write needs the nonce there: it fails closed.
8. **The nonce is bound to the login and to the clock.** It stops validating when the user logs in again (the session token changes), when the user changes, and after 24 hours at the latest. The verifier does not rotate or clear anything: the host rotates its own session and token (`middag-php-framework:FW-021`).
9. **A failure is a 403 with `csrf_token_mismatch`**, thrown by the gate as `MiddagCsrfTokenMismatchException` and rendered as `error = csrf_token_mismatch` on every surface and every format. It is not a 419: the Inertia client treats 419 as an expired session.
10. **Opt-out and token id are the framework's.** `#[Csrf(disabled: true)]` counts only in the body of the concrete controller class (on the class, or on a method the class itself declares) or on a closure, and an opt-out on an ancestor, in a trait or on an inherited method is ignored. `middag:routes:access` shows the state in its `csrf` column and `--strict` lists every exempt route. The attribute `#[Nonce]`, its `param` and `require` fields and `NonceDeclaration` are not part of the package; `#[Csrf(id: 'action')]` replaces `#[Nonce('action')]`, and `#[Csrf(disabled: true)]` replaces `#[Nonce(require: false)]`.
11. **Public routes follow the same rule** (`WP-008`, rules 6 and 22): an unsafe request to a public route needs a nonce or `#[Csrf(disabled: true)]`. For an anonymous caller the nonce is not a secret, because every anonymous visitor holds the same value for one action. It protects no session, because there is none, and the same-origin check still applies. A webhook declares the opt-out and authenticates the request another way.
12. **The Inertia adapter shares the token under the framework's prop name.** The prop is `csrfToken`, shared by the framework's `CsrfTokenShareListener` after the gate accepted the request; the adapter's own `csrf_token` prop and `InertiaAdapter::nonceAction()` are not part of the class.

13. **The request origin is the site's, never the `Host` header.** This is the one rule, and `WP-007` follows it. The same-origin check compares `Origin` and `Referer` with the scheme, host and port that `WpRequestFactory` takes from the stored option `home` on front and REST requests and from the stored option `siteurl` on admin requests (`get_option()`, parsed with `parse_url()`). `home_url()` and `site_url()` are not used for this: both switch the scheme with `is_ssl()` (`wp-includes/link-template.php:3471-3476`, `:3543`, `:3933-3934`), so behind a TLS proxy with `is_ssl()` false they would answer `http://` and every admin POST would fail the origin check. A forged `Host` header changes neither the origin nor a generated absolute URL, a same-origin POST that arrives through a reverse proxy on an internal host name is accepted, and a site whose `siteurl` differs from `home` (another host, or `FORCE_SSL_ADMIN`) checks each surface against its own URL.
14. **No `XSRF-TOKEN` cookie on WordPress; the request attribute stays.** The framework's `XsrfCookieListener` writes the `XSRF-TOKEN` cookie with the page nonce (`middag-php-framework:FW-021`). The cookie name is fixed, so two plugins on one site would overwrite each other's token, and on REST its value never validates. An `@internal` listener `Middag\WordPress\Http\Security\WpXsrfCookieGuard` on `kernel.response` at priority -150 (between `XsrfCookieListener` at -100 and `SessionCacheControlListener` at -1000) removes that cookie from every response with `ResponseHeaderBag::removeCookie()`. A client reads the token from the `csrfToken` prop or the `X-WP-Nonce` response header. The guard never removes the request attribute `_middag_csrf_token`, which makes `SessionCacheControlListener` mark a response that embeds a token `private`.

## Symfony reference

Versions checked: `symfony/security-csrf` 7.4 v7.4.25 and 8.1 v8.1.0; `symfony/security-http` 7.4 v7.4.24 and 8.1 v8.1.12; `symfony/http-foundation` 7.4 v7.4.25 and 8.1 v8.1.13. Every line below was opened in the package: the 7.4 lines in the 7.4.25 tree of the framework's kernel worktree, the 8.1 lines in the v8.1.13 tree (`security-csrf` v8.1.0), not in the older 8.1.5 checkout of the framework repository, where `Request.php` lines differ. "Same" means the same line on both lines.

| Behaviour | Symfony 7.4 | Symfony 8.1 |
|---|---|---|
| A token is created and validated by an id | `security-csrf CsrfTokenManager.php:66`, `:95` | same |
| The same-origin check (`Sec-Fetch-Site`, `Origin`, `Referer`) is a separate logic from the token | `security-csrf SameOriginCsrfTokenManager.php:58`, `:236` | `SameOriginCsrfTokenManager.php:58`, `:261` |
| CSRF is declared per route | `security-http Attribute/IsCsrfTokenValid.php:17` | `IsCsrfTokenValid.php:18` |
| A method override applies to a POST; `_method` only after `enableHttpMethodParameterOverride()` | `http-foundation Request.php:1279`, `:1281`, `:723` | `Request.php:1279`, `:1281`, `:753` |
| A request is safe by `isMethodSafe()`; the real method is separate | `Request.php:1516`, `:1311` | `Request.php:1509`, `:1311` |
| `ResponseHeaderBag::removeCookie()` removes the `XSRF-TOKEN` cookie | `http-foundation ResponseHeaderBag.php:162`, `:171` | same |
| `getSchemeAndHttpHost()` and `getPayload()` feed the origin target and the `_token` candidate | `Request.php:1075`, `:1611` | `Request.php:1075`, `:1604` |

WordPress 6.9.4 host references (paths under the WordPress root):

| Behaviour | Reference |
|---|---|
| `wp_verify_nonce()`: action, user id, session token and tick; 0 to 12 and 12 to 24 hours | `wp-includes/pluggable.php:2468-2500` |
| `wp_create_nonce()`; `wp_nonce_tick()` | `wp-includes/pluggable.php:2531-2545`, `:2438` |
| A logged-out visitor has user id 0 and the `nonce_user_logged_out` filter | `wp-includes/pluggable.php:2468-2475`, `:2531-2537` |
| `wp_get_session_token()` reads the `logged_in` cookie | `wp-includes/user.php:3631` |
| `rest_cookie_check_errors()`: `_wpnonce` or `X-WP-Nonce`; no nonce means user 0; `wp_rest` is the action | `wp-includes/rest-api.php:1109-1150`, `:1127-1141` |
| A refreshed `wp_rest` nonce is sent in `X-WP-Nonce` | `wp-includes/rest-api.php:1149` |
| The login cookie names | `wp-includes/default-constants.php:275-290` |
| `home_url()`, `site_url()`; their scheme follows `is_ssl()` | `wp-includes/link-template.php:3441`, `:3513`, `:3471-3476`, `:3543`, `:3933-3934` |
| `check_admin_referer()`, `check_ajax_referer()` end the request on failure | `wp-includes/pluggable.php:1368`, `:1413` |

## Deliberate exceptions

| Exception | Reason |
|---|---|
| The nonce action is `<componentName>:<tokenId>`, not the bare token id. | The default id `middag` is shared by every plugin, and the nonce has no other plugin-specific input. |
| REST ignores the route's `#[Csrf(id: ...)]`. | `wp_rest` is the one action core verifies and a REST client holds. A per-route REST token needs a second delivery channel. |
| The token is not masked per response. | Symfony masks its token to defeat compression side channels. The WordPress nonce is a fixed value for the tick, ten characters long, and WordPress itself delivers it in clear on every page. Masking would make the value unverifiable by `wp_verify_nonce()`. |
| A nonce is valid for the whole 12 to 24 hour window and is not single-use. | It is WordPress's own contract, and Symfony's session token is also valid for the whole session. |
| The nonce of a logged-out visitor is accepted as a CSRF token. | It is not a secret and protects no session. Keeping the check applies the same-origin step and one rule for every caller. |
| `WpNonceVerifier` answers the stateless case through the framework's hook. | The framework owns `isRequestValid()` once for every host, `final`, and calls `statelessRequestIsValid()` when the host session reports no session, after its same-origin check for an ambient credential and before it otherwise. The verifier returns `true` from the hook for a stateless request and `null` for every other, so every other request goes through the framework method unchanged; it overrides no other step. |
| A REST request with a validated non-cookie credential is exempt from the nonce. | An application password is HTTP Basic: a browser re-sends it on its own only after the user typed it into the browser's native dialog, which a REST client never asks for. A bearer token is never re-sent by a browser, and the plugin's `bearerTokenCheck` confirms it was validated. A header alone, an ambient credential or a login cookie never exempts a request. WordPress core skips its own nonce check on the same condition (`wp-includes/rest-api.php:1120`). |
| The `XSRF-TOKEN` cookie is not sent. | Its name is fixed by the framework and shared by every plugin of the site, so the last plugin to write it would break the others' clients. The prop and `X-WP-Nonce` carry the token. |
| The origin comes from the stored `home` or `siteurl` option, not from Symfony's trusted hosts. | WordPress configures its URLs, not a host list; the request's own `Host` header is never trusted for the origin (`WP-007`). |
| Admin pages and REST share one verifier class with two actions. | The host has two token channels for one fact (the logged-in session): the page nonce and the REST nonce. One class keeps the origin check, the candidate rule and the failure code in one place. |

## Tests that prove it

Test classes live under `tests/` of `middag-io/wordpress`. The REST-specific nonce cases are in `RestNonceTest` of `WP-008`.

| Clause | Test | State |
|---|---|---|
| `WpNonceVerifier` extends the framework verifier | tests/Security/WpNonceVerifierTest::extendsTheFrameworkVerifier | planned |
| `WpNonceVerifier` is the CSRF port of the compiled gate; a container without a CSRF verifier, or whose gate gets another or a decorated verifier, from `services()` or from a plugin compiler pass of any type, fails its boot (`WpAccessCheck::verify()` after `compile()`, WP-008 rule 3) | tests/Runtime/WpBootstrapAccessCompositionTest::theCompiledGateDecidesWithTheThreeWordPressPorts, ::withoutTheCsrfVerifierTheBootFails, ::aPluginCannotBindAnAlwaysValidCsrfVerifier, ::aPluginCannotDecorateTheCsrfVerifier, ::aPluginPassLastInBeforeRemovingCannotSwapTheCsrfVerifier, ::aPluginPassAfterRemovingCannotSwapTheCsrfVerifier | coded |
| The nonce action is `wp_rest` on REST and `<component>:<tokenId>` on pages | tests/Security/WpNonceVerifierTest::theActionIsWpRestOnRest, ::theActionIsTheComponentAndTheTokenIdOnPages | planned |
| `actionUrl()` signs a GET link with the nonce of `<component>:<tokenId>`, never one another plugin accepts | tests/Security/WpNonceVerifierTest::anActionUrlCarriesTheNonceOfTheComponentAndTheTokenId | coded |
| `getToken()` and `isTokenValid()` go through `SecuritySupport`; no other class calls a nonce function | tests/Security/WpNonceVerifierTest::tokensGoThroughTheSecuritySeam, tests/Architecture/NoNonceFunctionOutsideTheSeamTest::onlySecuritySupportCallsNonceFunctions | planned |
| On pages a nonce of another plugin is refused; on REST the action is `wp_rest`, which WordPress gives every plugin, and a component nonce is refused | tests/Security/WpNonceVerifierTest::aNonceOfAnotherPluginIsRefused, tests/Integration/Http/WpRestKernelAuthorizeTest::csrfRejectedIs403CsrfTokenMismatch | coded |
| A nonce of another action, another user or an old login session is refused | tests/Security/WpNonceVerifierTest::aNonceOfAnotherActionIsRefused, ::aNonceOfAnotherUserIsRefused, ::aNonceOfAnOldSessionIsRefused | planned |
| The nonce stops validating after a new login, after a change of user and after 24 hours | tests/Security/WpNonceVerifierTest::aNonceStopsValidatingAfterANewLogin, ::aNonceStopsValidatingForAnotherUser, ::aNonceStopsValidatingAfter24Hours | planned |
| Candidates are `X-WP-Nonce`, `_wpnonce` in the payload and the query, then the framework's | tests/Security/WpNonceVerifierTest::candidatesAreInTheDocumentedOrder | planned |
| A foreign `Origin`, `Referer` or `Sec-Fetch-Site` is refused with a valid token, against the stored site URL and never the `Host` header | tests/Security/WpNonceVerifierTest::aForeignOriginIsRefusedEvenWithAValidToken (admin and front), tests/Integration/Http/WpRestKernelAuthorizeTest::csrfRejectedIs403CsrfTokenMismatch (REST, real WordPress), tests/Http/WpRequestFactoryRestTest::aForgedHostHeaderChangesNothingOnRest | coded |
| Safe methods pass; a method override never makes an unsafe request safe | tests/Security/WpNonceVerifierTest::safeMethodsPass, ::aMethodOverrideNeverMakesAnUnsafeRequestSafe | planned |
| The verifier passes the framework kit, honouring the token id on pages | tests/Security/WpNonceVerifierConformanceTest::honoursTokenId (extends `CsrfTokenVerifierConformanceTestCase`; the kit methods run inherited) | coded |
| Every unsafe method on admin, front, public and REST surfaces is checked in the gate, after login and capability | tests/Http/CsrfOnEverySurfaceTest::everyUnsafeMethodIsCheckedInTheGate, ::anAnonymousCallerGetsLoginRequiredNotCsrf | planned |
| `#[Csrf(id: ...)]` makes the route check that id; `#[Csrf(disabled: true)]` opts out only in the concrete body | tests/Security/WpCsrfAttributeTest::csrfIdIsTheNonceAction, ::disabledCountsOnlyInTheConcreteBody | planned |
| `#[Nonce]`, `NonceDeclaration` and `CsrfGuard` do not exist, and no registrar or controller base checks a nonce | tests/Architecture/NoParallelAuthenticationTest::noRequestAuthenticatorNoWpHttpKernelNoNonceAttributeNoCsrfGuard, tests/Architecture/NoSecondGateTest::theAdminRegistrarHasNoAccessCode | coded |
| A stateless request is valid through the stateless hook, after the origin check for an application password and from any origin for a confirmed bearer token, and still needs the capability | tests/Security/WpNonceVerifierTest::aStatelessRequestIsValidThroughTheStatelessHook, tests/Security/WpNonceVerifierTest::aBearerThePluginConfirmsIsValidFromAnyOrigin, tests/Security/RestNonceTest::anApplicationPasswordRequestIsStateless, ::aStatelessRequestStillNeedsTheCapability | coded |
| Over real HTTP, a write by an application password with no login cookie and no `X-WP-Nonce` is granted, and a read by the same credential too; the same write with a `Origin`, `Sec-Fetch-Site` or `Referer` header naming another origin is a 403 `csrf_token_mismatch`; a user without the capability gets 403 `forbidden`; a login cookie WordPress does not validate with the application password is a 403 `csrf_token_mismatch`, and a valid login cookie without the nonce is demoted by WordPress to the logged-out user (401), whatever `Authorization` header comes with it; the plugin's signed session cookie sent with the application password opens no session, sets no cookie and keeps the write stateless | tests/Integration/Http/RestStatelessWriteOverHttpTest::anApplicationPasswordWriteNeedsNoNonce, ::aBrowserHeaderNamingAnotherOriginIsStillRefused, ::aStatelessWriteStillNeedsTheCapability, ::aLoginCookieWithoutANonceIsRefusedWhateverAuthorizationHeaderComesWithIt, ::thePluginSessionCookieDoesNotMakeAnApplicationPasswordWriteCookieBased | coded |
| `isStateless()` is the authenticator's (WP-008); a header alone, an ambient credential with a header, an admin or front request and an anonymous caller stay cookie-based | tests/Http/Auth/WpAuthenticatorStatelessTest::aHeaderAloneIsNeverStateless, ::anAmbientCredentialWithAHeaderIsCookieBased, ::adminAndFrontAreNeverStateless, ::anonymousIsNeverStateless (WP-008) | coded |
| The verdict is a per-process fact answered for the `Request` objects the factory built; no request attribute, header, query key or body key can claim it, and a `Request` a caller built is never stateless | tests/Http/Auth/WpAuthenticatorStatelessTest::aRequestTheFactoryDidNotBuildIsNotStateless (WP-008), tests/Security/RestNonceTest::aClientCannotClaimStatelessness | coded |
| `isRequestValid()` is the framework's `final` method; the verifier answers only the stateless hook, `null` for every request that is not stateless, so every other request goes through the framework method | tests/Security/WpNonceVerifierTest::onlyTheStatelessHookIsAnswered | coded |
| A cookie, an anonymous and a page request are never stateless | tests/Security/RestNonceTest::aCookieRequestNeedsTheWpRestNonce, ::anAnonymousAndAPageRequestAreNeverStateless | coded |
| The request origin, scheme included, is that of the stored `home` option on front and REST and the stored `siteurl` on admin, also behind a TLS proxy with `is_ssl()` false; a forged `Host` header changes neither the origin nor a generated URL; a same-origin POST behind a proxy is accepted; `siteurl` different from `home` checks each surface against its own URL | tests/Security/WpNonceVerifierTest::theOriginIsTheSiteUrl, ::aForgedHostHeaderChangesNothing, ::aSameOriginPostBehindAProxyIsAccepted, ::siteurlDifferentFromHomeChecksEachSurface, ::aTlsProxyWithIsSslFalseKeepsTheStoredScheme | planned |
| The `XSRF-TOKEN` cookie is removed from every response; the request attribute `_middag_csrf_token` is never removed | tests/Http/Security/WpXsrfCookieGuardTest::theCookieIsRemovedFromEveryResponse, ::theRequestAttributeIsNeverRemoved | coded |
| A failed token check is a 403 `csrf_token_mismatch`, never a 419 | tests/Http/CsrfFailureRendersForbiddenTest::everySurfaceAnswers403CsrfTokenMismatch | coded |
| The Inertia adapter shares the nonce as `csrfToken` after the gate accepted the request, and has no `csrf_token` prop | tests/Http/Inertia/InertiaAdapterCsrfShareTest::sharesTheNonceAsCsrfToken, ::hasNoCsrfTokenProp | planned |
| An unsafe request to a public route needs the nonce or the opt-out | tests/Http/PublicRouteCsrfTest::aPublicPostNeedsTheNonceOrTheOptOut | coded |
| Two plugins in one request: a nonce of one is refused by the other | tests/Runtime/TwoPluginsOneRequestTest::eachPluginDecidesWithItsOwnMapAndNonce (WP-011) | coded |

### Amendment of 2026-12-07: the plugin's default token id and the stateless order

`middag-io/framework` 2.0.0-rc.15 derives the default CSRF token id from the component identity, and asks the stateless hook before the same-origin check when the request carries no ambient credential. Rules 1, 4 and 7, the Deliberate exceptions and the tests above read as amended:

- The default token id of a route is the component name, normalized by the framework (lower case, every character outside `[a-z0-9_]` turned into `_`). The nonce action keeps the component prefix (rule 3), so it reads `<componentName>:<id>`. `AdminRouteRegistrar` gives a request that matches no route the reader's `defaultCsrfTokenId()`, so a missing route and a route of another page refuse alike.
- An `Authorization` header with a scheme other than `Bearer`, a `PHP_AUTH_USER`, `PHP_AUTH_DIGEST`, `AUTH_TYPE` or `REMOTE_USER` the server fills in (or its `REDIRECT_` copy), or a verified TLS client certificate (`SSL_CLIENT_VERIFY` is `SUCCESS`), read from the request, `$_SERVER` and `$_ENV`, is an ambient credential: the origin check runs before the hook. WordPress reads an application password from HTTP Basic, so it stays origin-checked. A bearer token that the plugin's `bearerTokenCheck` confirms is accepted from any origin, as a browser never attaches one by itself.

## Consumer impact

**WordPress plugins (consumer plugins)**
- An admin or front action that posts needs the `csrfToken` prop: the client sends it in `X-WP-Nonce`, `X-CSRF-Token`, `X-XSRF-TOKEN`, `_wpnonce` or `_token`. A client that posts without it gets a 403. A client that read the `XSRF-TOKEN` cookie reads the prop instead.
- `#[Nonce('action')]` becomes `#[Csrf(id: 'action')]` and the client reads the token for that id from `WpNonceVerifier::getToken()`. `#[Nonce(require: false)]` becomes `#[Csrf(disabled: true)]`, with a reason in review, because `middag:routes:access --strict` lists it.
- A REST client that already sends `X-WP-Nonce` keeps working. A client that authenticates with an application password, or with a bearer token that the plugin's `bearerTokenCheck` confirms, and sends no login cookie needs no nonce; with an application password, a `Sec-Fetch-Site`, `Origin` or `Referer` header that names another origin is still refused, and a confirmed bearer token is accepted from any origin. Any other request needs the nonce, whatever header it sends.
- A client that builds the page nonce itself for a route without its own token id uses `<componentName>:<id>`, the id being the component name in lower case with every character outside `[a-z0-9_]` turned into `_`, not `<componentName>:middag`; the `csrfToken` prop already carries it.
- A plugin that logs a user in early (a plugin that calls `wp_set_current_user()`, signs in by a query parameter, or reads an SSO cookie) gets no CSRF exemption.

**WordPress boilerplate**
- The boilerplate's admin form posts with `csrfToken`, its REST controller is called with `X-WP-Nonce`, and its webhook declares `#[Csrf(disabled: true)]`. One test posts without a token and reads the 403 body.

**Demo's WordPress shell**
- The shell's forms use the same `csrfToken` prop as the standalone and Moodle shells. Its end-to-end suite posts with a valid token, with none, and with the nonce of the other plugin in the same request.
