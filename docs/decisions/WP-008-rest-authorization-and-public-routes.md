---
title: 'Access by default on WordPress: one gate for pages, REST and public routes, with the nonce as the host CSRF token'
status: accepted
date: 2026-12-04
last-updated: 2026-12-06
lang: en
domains: [wordpress, http, security]
deciders: [leadership]
decision: 'WordPress does not decide access itself: it plugs a login strategy (the logged-in WordPress user), a capability strategy (WpCapabilityChecker over a consumer WpCapabilityMap) and a nonce verifier into the framework gate; every route requires login by default on every surface and every route that is not public declares a capability, a public route exists only by #[Auth(login: false)] bound at boot, the REST permission_callback calls AccessGate::decide() for both registrars, CSRF is the nonce (wp_rest on REST, the route token id on pages) and does not apply to a REST request whose credential WordPress validated as stateless, and host callbacks outside the kernel are a closed table of gated user callbacks and ungated system callbacks.'
related: ["middag-php-framework:FW-001", "middag-php-framework:FW-002", "middag-php-framework:FW-010", "middag-php-framework:FW-014", "middag-php-framework:FW-015", "middag-php-framework:FW-018", "middag-php-framework:FW-020", "middag-php-framework:FW-021", "middag-php-framework:FW-022", "middag-php-framework:FW-024", "middag-php-moodle:MDL-022", "middag-php-moodle:MDL-024", WP-001, WP-004, WP-005, WP-007, WP-011]
enforced_by:
  mdgstan: []
  docs: []
---

# WP-008: Access by default on WordPress: one gate for pages, REST and public routes, with the nonce as the host CSRF token

## Context

Access on WordPress is decided in six places that disagree. Each one has a source.

- **Two REST registrars with two authorization models.** `RestRouteRegistrar` refuses a controller that declares `#[Auth]` and leaves authorization to the permission callbacks the controller passes to `register_rest_route()` (`src/Http/Routing/RestRouteRegistrar.php:90-100`). `RestRouteAttributeRegistrar` reads `#[Auth]` through `WpRestKernel::authorize()` (`src/Http/Routing/RestRouteAttributeRegistrar.php:123`).
- **A third model in the controller base.** `AbstractWpRestController::permissionCheck()` passes `OPTIONS` and checks login only (`src/Http/Controller/AbstractWpRestController.php:46-54`). `adminPermissionCheck()` asks whether the user has the `administrator` role (`:61-75`, `src/Http/Auth/WpSessionAuthenticator.php:46-51`). `publicPermissionCheck()` returns `true` for every caller and every method (`:78`).
- **A parallel authentication contract.** `RequestAuthenticatorInterface::resolveUser(WP_REST_Request): WP_Error|WP_User|null` (`src/Http/Contract/RequestAuthenticatorInterface.php:33-53`) exists next to the framework's `AuthenticatorInterface`. A user id is a `WP_User` object there, not `int|string`.
- **The kernel decides login and capability by itself, and not CSRF.** `WpRestKernel::authorize()` lets `OPTIONS` through (`src/Http/WpRestKernel.php:107`), reads `#[Auth]` with its own path rules (`:344-387`), and passes a domain capability key to `user_can()` as if it were a WordPress capability (`:305-318`). Nothing checks a nonce: only WordPress core does, and only for a cookie-authenticated caller (`wp-includes/rest-api.php:1109-1150`).
- **The admin path has its own gate.** `AdminRouteRegistrar` checks a capability from a per-page table (`src/Admin/AdminRouteRegistrar.php:420-423`) with a default of the core capability `manage_options` (`:84`, and `src/Admin/MenuPage.php:43`), and a nonce with its own order (`:305-332`).
- **The public route has no access, no method and no capture.** `PublicRouteRegistrar::addRoute(string $name, string $regex, callable $handler)` (`src/Http/Routing/PublicRouteRegistrar.php:69`) runs the handler for any method, and `dispatch()` reads the route name from `get_query_var()` (`:119-128`).

The last point is a vulnerability, not a style problem. WordPress resolves a public query variable from `$_POST`, then `$_GET`, and only then from the rewrite match (`wp-includes/class-wp.php:319-336`). A client that sends `?<plugin>_route=<name>` on any URL makes `dispatch()` run that handler without the rewrite rule having matched, and the same applies to every capture carried by a query variable.

The framework fixes one answer for every host: one function decides login, then capability, then CSRF, for every route, and a declaration whose port is missing fails the boot and fails closed at runtime (`middag-php-framework:FW-020`, `middag-php-framework:FW-021`). The REST permission callback is named in that record as a caller of the same function. The Moodle adapter plugs its strategies into that gate (`middag-php-moodle:MDL-024`). WordPress differs in four ways that this record resolves:

- REST arrives after WordPress has authenticated the caller and, for a cookie, checked the `wp_rest` nonce itself (`class-wp-rest-server.php:436`).
- A permission callback is a WordPress contract: it must exist (`wp-includes/rest-api.php:122-129`), its `false` becomes `rest_forbidden` with a status chosen by WordPress (`class-wp-rest-server.php:1258-1271`, `wp-includes/rest-api.php:1417-1419`), and WordPress also calls it to build the `Allow` header (`wp-includes/rest-api.php:877-879`).
- There are two kinds of caller. A cookie caller is a browser and needs CSRF protection. An application-password or bearer-token caller is stateless and does not.
- Several plugins share one process, so the nonce action and the capability names of one plugin must not be accepted by another.

Rejected alternatives:

| Alternative | Why not |
|---|---|
| Keep `RequestAuthenticatorInterface` next to `AuthenticatorInterface` | Two authentication contracts decide the same fact. A route would have a login rule per surface. |
| Keep the imperative registrar's controller-supplied permission callbacks and document them | Two authorization models that drift. The controller that forgets a callback registers an open route, and `publicPermissionCheck()` is that route by name. |
| Skip CSRF on REST because WordPress core checks `wp_rest` | Core checks only for a cookie-authenticated caller, only through `rest_authentication_errors`, and a plugin can unhook it. The gate checks again and costs one `wp_verify_nonce()`. |
| Use `check_admin_referer()` or `check_ajax_referer()` | Both end the request with `wp_die()` on failure (`wp-includes/pluggable.php:1368`, `:1413`), so the gate could not choose the 403 body. |
| Pass core capabilities (`manage_options`, `edit_posts`) in `#[Auth]` | A domain declaration then grants whatever WordPress grants to that role on the site, and a site that changes a role changes the plugin's authorization. |

## Decision

### One gate, three WordPress strategies

1. **No gate of its own.** The kernel runs the framework's `RouteAccessListener` on `kernel.controller` at priority 128 and `AccessGate::decide()` (`middag-php-framework:FW-020`). The library registers no other listener that decides login, capability or CSRF. The page controller base and the REST controller base carry no login, capability or nonce step. The classes `WpHttpKernel`, `CsrfGuard`, `NonceDeclaration`, `ControllerMethodOrigin`, `ControllerDeclarations`, `RequirementResolver`, the `#[Auth]` reader inside `WpRestKernel`, `RequestAuthenticatorInterface`, `RestRouteMiddlewareInterface` and the attribute `#[Nonce]` are not part of the package, and no alias stands in for them.
2. **`WpBootstrap::configure()` binds the ports**, always (`WP-011`):
   - `AuthenticatorInterface` to `WpAuthenticator`. It is not replaceable: a token plugin enters through `determine_current_user` (rule 7), and no product binds another authenticator;
   - `CapabilityCheckerInterface` to `WpCapabilityChecker`, built over the `WpCapabilityMap` of `WpProductOptions`. It is not replaceable: a product varies the map, not the checker;
   - `CsrfTokenVerifierInterface` to `WpNonceVerifier`. It is not replaceable either: `WP-004` owns the CSRF rule, and a product opts a route out with `#[Csrf(disabled: true)]` (rule 6), never with another verifier;
   - `AccessDefault::RequireLogin`;
   - `AccessGate` (with `sessionBound` true, because the host session storage of `WP-013` is bound), `AccessRequirementReader` and `WpCallbackGate` (rule 25);
   - `WpAccessPass` (`@internal`), the compile check of rule 4.
   The kernel, not `configure()`, adds the access check: `WpAccessCheck` (`@internal`) fails the boot unless the compiled container's access gate decides with these three classes under `AccessDefault::RequireLogin` and the framework's listener decides with that gate (rule 3), so neither a product's `services()` nor a product compiler pass of any type or priority can unbind, replace or decorate a port.
   The three classes are `final`, so the check compares the class exactly and no subclass stands in for one.
   A port reaches the gate and the listener by constructor injection and is never looked up in a container (`middag-php-framework:FW-022`).
3. **The fail-closed rule of the framework never fires for the library's own binding.** `WpBootstrap::configure()` binds the authenticator, so a WordPress product does not reach "login required, no authenticator". Without an authenticator the framework's `AccessConfigurationPass` would derive `AccessDefault::Public` and switch the CSRF step off, and without a checker it fails only for an action that declares a capability. `WpAccessCheck` checks the result, not the binding, and it is not a compiler pass: a product's `services()` runs after `WpBootstrap::configure()`, so a product pass of the same type and priority as any library pass, or of `TYPE_REMOVE` or `TYPE_AFTER_REMOVING`, would run after it and could still rewrite the gate. `WpKernel` instead calls `WpAccessCheck::verify()` on the `ContainerBuilder` right after `compile()` returned (build step 12, `WP-011`), where no compiler pass can follow. Before the compile, `WpAccessCheck::publish()` tags `middag.access_gate` (`HttpKernelFactory::ACCESS_GATE_ID`), `middag.listener.route_access`, `http_kernel` (`HttpKernelFactory::KERNEL_ID`) and `event_dispatcher` `middag.host_entry`, so all four stay public definitions that the removing passes neither inline nor drop, and the check reads them by id. It fails the boot with `LogicException`, naming the port and the class it found, when:
   - any of the four ids is not a public definition of the compiled container (removed, inlined or unpublished by a product pass);
   - the gate is not an `AccessGate`, its `$authenticator`, `$capabilities` or `$csrf` argument does not build exactly `WpAuthenticator`, `WpCapabilityChecker` or `WpNonceVerifier` (an inline definition is read as well as a reference), or its `$default` is not `AccessDefault::RequireLogin`;
   - the listener is not the framework's `RouteAccessListener`, its `$gate` argument is not a reference to `middag.access_gate`, or the `event_dispatcher` definition has no `addListener` call for it on `kernel.controller`, `__invoke`, priority 128 (rule 1);
   - the `event_dispatcher` definition has a method call other than `addListener` or `addSubscriber`. The names are compared lowercased, because PHP method names are case-insensitive (`removelistener` runs `removeListener()`, `AddListener` runs `addListener()`), and the list is closed: every `removeListener` or `removeSubscriber` call is refused whatever it names, since another id whose factory returns the same listener instance would detach it;
   - `event_dispatcher` is not built exactly as Symfony's `EventDispatcher`, the class `EventDispatcherRegistrar` registers, or is built by a factory or has a configurator;
   - `http_kernel` is not built exactly as Symfony's `HttpKernel`, the class `HttpKernelFactory` registers, or is built by a factory or has a configurator, its `$dispatcher` argument is not a reference to `event_dispatcher`, or the id `HttpKernelInterface` is not an alias that names `http_kernel` (missing, aliased to another id, or a definition of its own: code autowired on the interface, such as `AdminRouteRegistrar`, would dispatch without the access listener);
   - the `event_dispatcher` definition has an `addListener` call, in any letter case, on `kernel.controller` (or `ControllerEvent`) at priority `ReservedListenerPriorityPass::RESERVED_FROM` (64) or above, or with a priority that is not an integer, whose listener service is not of a class in `Middag\Framework\`, or an `addSubscriber` call whose subscriber class subscribes there, or is not a known subscriber. The framework's `ReservedListenerPriorityPass` runs in `TYPE_BEFORE_REMOVING` at priority -10, so a product pass after it could add such a listener; one that runs before the access listener can stop the event and skip the gate. The `Middag\Framework\` class-prefix exemption mirrors the framework's `ReservedListenerPriorityPass`, which exempts its own listeners by the same prefix: the two checks agree on who may listen in the reserved range;
   - an `addListener` or `addSubscriber` call on `event_dispatcher` has arguments that are not a list (`array_is_list()`) of at most three values (`addListener`) or one value (`addSubscriber`), or the constructor arguments of the gate, the access listener or `http_kernel` are not a list of at most as many values as the constructor takes. The check reads every one of these by position, while Symfony's `ContainerBuilder` and `PhpDumper` honour named keys (`'priority' => 1000`), integer gaps (`[0, 1, 7 => 1000]`) and reordered integer keys: such a shape could register a listener at 1000 before the access listener, or hand the gate an argument the check never read. The compile resolves named constructor arguments to positions, so the library's own wiring is always a list; the check refuses any other shape instead of guessing what it means.

   **Threat model.** Product code is trusted: it runs in the same PHP process as the library and can call any WordPress function or bypass the gate in plain PHP, so no container check can stop a hostile product. The post-compile check guards the access wiring against misconfiguration and against third-party or accidental compiler passes that would silently weaken it. It covers: the three ports and the `RequireLogin` default of the gate; the access listener, its gate, event, method and priority; the event dispatcher's class, its closed list of calls and their argument shape; the HTTP kernel's class, its dispatcher and the `HttpKernelInterface` alias; and no product listener in the reserved range of `kernel.controller`.

   **Planned, not coded.** When the admin entry is wired (rule 23), `AdminRouteRegistrar` is registered by the library with its kernel argument set to the reference `http_kernel`, not autowired on `HttpKernelInterface`, and the same post-compile check verifies that argument the way it verifies the `$dispatcher` argument of `http_kernel`, under the same list-shape rule.

   A product pass that removes the authenticator alias between the binding and the framework pass, swaps the verifier or drops the authenticator last in `TYPE_BEFORE_REMOVING` (`PHP_INT_MIN`), in `TYPE_REMOVE` or in `TYPE_AFTER_REMOVING`, points the listener at another gate, unregisters the listener, gives the dispatcher any call but `addListener` or `addSubscriber` (in any letter case), replaces the event dispatcher or the HTTP kernel (by class or factory, or by another dispatcher argument, or by removing, repointing or redefining the `HttpKernelInterface` alias), adds a product listener in the reserved range of `kernel.controller`, or gives a dispatcher call or an access constructor arguments that are not a positional list, in any pass type up to `TYPE_AFTER_REMOVING` at `PHP_INT_MIN`, therefore fails the boot. One check does the job: the compiler pass that ran last in `TYPE_BEFORE_REMOVING` is gone, because the post-compile check gives the same messages and a pass could always be followed by another. `AccessConfigurationPass` of the framework stays active as its own guard: it names the route and the class, and it refuses an unbound verifier first. The warm boot does not compile: it loads a dump that `WpKernel` writes only after `verify()` passed on the cold build of the same key (`WP-011`, "Compiled container and its dump"), so the dumped container was verified at its build. The failed boot leaves the plugin inert and writes no dump (`WP-011`).

### Login by default, public by explicit opt-out

4. **Every surface requires login by default, and login is never enough.** A route with no `#[Auth]` on a page controller, a REST controller or a public route requires login (`AccessDefault::RequireLogin`, source `Undeclared`). A request whose `check()` is false is refused before middleware, argument resolution and the action. On WordPress any visitor can be a logged-in user: a subscriber on a site with `users_can_register`, a WooCommerce customer. So every route that is not public declares at least one capability: `WpAccessPass` reads every admin, front and REST route, and every user-callback action (rule 25), with `AccessRequirementReader` and fails the compile with `LogicException`, naming the route, the controller and the action, when the route requires login and declares no capability. For an admin route the page's own requirement counts (rule 23). The library has no default capability and no form that means "any logged-in user": a product that wants a route for every user grants its own capability to every role it means, subscriber included, and maps it.
5. **Public only by opt-out.** A route is public only with `#[Auth(login: false)]` in the body of the concrete controller class, on the class or on a method that class itself declares. An opt-out on an ancestor, in a trait or on an inherited method is ignored, and `#[Auth]` on an interface is a `LogicException` (`middag-php-framework:FW-020`). The opt-out is read by `AccessRequirementReader`, once, at the boot check and at every request, so it is bound at boot: the attribute is the only declaration, and no registrar parameter, constant or filter makes a route public.
6. **A public route is not exempt from CSRF.** A POST to a route that is public by `#[Auth(login: false)]` needs a valid nonce unless the route declares `#[Csrf(disabled: true)]` too. A webhook receiver declares both. `middag:routes:access --strict` lists every `csrf` state `exempt`.

### `WpAuthenticator`

7. **`Middag\WordPress\Http\Auth\WpAuthenticator` is `final`, `@api`.** It implements `Middag\Framework\Http\Auth\AuthenticatorInterface` and replaces `WpSessionAuthenticator`: `__construct(?Closure $bearerTokenCheck = null, ?LoggerInterface $logger = null)`, where `$bearerTokenCheck` is `WpProductOptions::$bearerTokenCheck` (`WP-011`).

   ```php
   public function login(int|string $userId, array $attributes = []): void;   // LogicException
   public function logout(): void;                                            // LogicException
   public function check(): bool;
   public function id(): ?int;
   public function user(): ?array;
   public function loginPath(): string;
   public function isStateless(Request $request): bool;                      // @internal
   ```

   - **`check()` is true only for a real logged-in user.** It is `is_user_logged_in()` (`wp-includes/pluggable.php:1258`) with a user id above 0 (`get_current_user_id()`, `wp-includes/user.php:726`). On multisite it is also false for a user who is not a member of the current site and is not a network super admin (`is_user_member_of_blog()`, `wp-includes/user.php:1162`). The logged-out user (`ID` 0) is never authenticated.
   - **The user is the one WordPress resolved.** `check()` reads the current user after WordPress authenticated the request: on REST, after `check_authentication()` (`class-wp-rest-server.php:436`), which includes the cookie, the nonce demotion of `rest_cookie_check_errors()` (`rest-api.php:1130-1137` sets the user to 0 when a cookie request carries no nonce) and an application password (`wp-includes/user.php:521-540`). The authenticator never calls `wp_set_current_user()`.
   - **`id()`** is `?int`: `null` for anonymous. **`user()`** is `array{id: int, login: string, display_name: string, email: string, roles: list<string>}` or `null`; it never carries `user_pass`, `user_activation_key` or a session token.
   - **`loginPath()`** is `wp_login_url()` (`wp-includes/general-template.php:446`), a full URL.
   - **Only the authenticator says which request is stateless, and only after WordPress validated the credential.** The verdict is a fact of the physical request, not of a `Request` object. The authenticator computes it once per process, at the first `isStateless()` call, after `is_user_logged_in()` has run `determine_current_user`, from WordPress's state and the superglobals of the physical request. It is true only when every condition holds:
     - the request is a REST request (`wp_is_serving_rest_request()`); an admin or front request is never stateless;
     - a user is logged in; an anonymous request is never stateless;
     - WordPress validated a non-cookie credential: an application password (`rest_get_authenticated_app_password() !== null`, `wp-includes/rest-api.php:1210`), or a bearer token that the product's `bearerTokenCheck` confirms (`Closure(): bool`, the product's own answer to "the token plugin authenticated this request"). Without that closure a `Bearer` header is never stateless, and the presence of an `Authorization` header decides nothing: a page of another origin can send `Authorization: Bearer x`, and a user that another ambient credential resolved (an SSO cookie, `REMOTE_USER`, a client certificate) stays cookie-based whatever header comes with it;
     - the physical request carries none of the WordPress login cookies (`AUTH_COOKIE`, `SECURE_AUTH_COOKIE`, `LOGGED_IN_COOKIE`, `wp-includes/default-constants.php:275-290`).
     `isStateless(Request $request): bool` (`@internal`) returns that verdict for a `Request` that `WpRequestFactory` built from the physical request and registered with the authenticator (`@internal` `adopt(Request $request): void`, kept in a `WeakMap`, never a request attribute), and false for any other `Request`: one a caller built, or one whose bags did not come from the physical request. `WpRestKernel` converts each `WP_REST_Request` once (a `WeakMap<WP_REST_Request, Request>`) and passes the same object to `authorize()` and to `handle()`, so the permission callback, the kernel's listener, a batch item and a REST request handled as a sub-request all get the same answer. Everything else is cookie-based: a user set early by a plugin with `wp_set_current_user()`, an auto-login by query parameter, and a request that sends a login cookie with any header. There is no request attribute (`WP-004`, rule 7).
   - **Host error codes are a closed list.** The authenticator reads the outcome that WordPress recorded for the request: the application-password status (`rest_application_password_check_errors()`, `wp-includes/rest-api.php:1227-1243`) and the `rest_authentication_errors` result that `WpRestKernel` records on a filter of priority 100 (`class-wp-rest-server.php:172-197`). `check()` is `false`, "not authenticated", for exactly these codes: `rest_cookie_invalid_nonce` (`wp-includes/rest-api.php:1145`), `incorrect_password`, `invalid_username`, `invalid_email`, `application_passwords_disabled` and `application_passwords_disabled_for_user` (`wp-includes/user.php:415-431`, `:503`). Any other `WP_Error` code (a plugin can add codes through `wp_authenticate_application_password_errors`, `user.php:478`) makes `check()` throw `WordPressAdapterException`. On REST the permission callback runs first, catches it, logs it at `critical` and answers `forbidden` with 403 (rule 16); on an admin or front request the kernel's error listener answers 500. Both fail closed.
   - **`login()` and `logout()` throw `LogicException`.** WordPress owns the session: `wp-login.php` and `wp_logout()` (`wp-includes/pluggable.php:740`). The library never starts a PHP session and never changes the login cookie.

### Capability: the consumer's own table

8. **`Middag\WordPress\Security\WpCapabilityMap` is `final readonly`, `@api`, and the consumer supplies it.**

   ```php
   /**
    * @param array<string, string> $capabilities domain key => WordPress capability name
    * @param list<string>          $own          the capabilities the plugin registers, from CapabilityRegistrar::declared()
    * @param list<string>          $objectScoped domain keys whose declaration scope carries a WordPress object id
    */
   public function __construct(array $capabilities, array $own, array $objectScoped = []);
   public function capabilityFor(string $key): ?string;
   public function isObjectScoped(string $key): bool;
   /** @return array<string, string> */
   public function all(): array;
   ```

   - **The map is a bijection onto the plugin's own capabilities.** The constructor throws `InvalidArgumentException` when two keys map to one capability, when a mapped value is not in `$own`, when a value of `$own` is not mapped, when a value is not `^[a-z][a-z0-9_]*$`, or when an `$objectScoped` key is not a key of the map.
   - **Never a core capability.** The constructor also throws when a mapped value is a case of `WpCapability` or `WooCommerceCapability`. A product that needs a decision that WordPress core already owns, such as "may manage plugins", grants its own capability to the role and maps the key to it.
   - **`CapabilityRegistrar::declared(): list<string>`** is a new public method (`@api`) that returns the distinct normalized capability names the registrar grants. The composition passes it as `$own`, so the map and the registrar cannot drift.
   - The library ships no default entries.
9. **`Middag\WordPress\Security\WpCapabilityChecker` is `final readonly`, `@api`.**

   ```php
   public function __construct(WpCapabilityMap $map, ?LoggerInterface $logger = null);
   public function isGranted(CapabilityRequirement $requirement): bool;
   ```

   It denies whatever it cannot evaluate, and never throws. It reads the key of the requirement (or of the definition it built for a definition class), maps it, and calls `current_user_can()` (`wp-includes/capabilities.php:913`) for the current user. The current user on REST is the one WordPress resolved from the cookie, the application password or the token plugin, so the check never reads a user object the checker made up. It denies when:
   - the key is not in the map;
   - the scope is `null`, or is not `system`/`0`, and the key is not object-scoped (`$requirement->scope($definition)`, `middag-php-framework:FW-018`);
   - the key is object-scoped and its object id, resolved by the order of `WP-005` (requirement option, definition option, declaration scope), is not a non-negative integer. An object id of 0 is a global check;
   - `current_user_can()` or the definition throws (logged, then denied).

   A multisite super admin passes a capability that exists, as `has_cap()` decides (`wp-includes/class-wp-user.php:784`), and `do_not_allow` grants nothing.
10. **The menu receives the mapped capability, and the gate still decides.** `MenuPage` and `SubMenuPage` carry a domain key: `MenuPage::__construct(string $pageTitle, string $menuTitle, string $capabilityKey, string $icon = '', ?int $position = null, string $routeBase = '/')` and `SubMenuPage` with `?string $capabilityKey`, where `null` means the key of the main page. `AdminRouteRegistrar::register(MenuPage $main, array $subPages): void` passes `WpCapabilityMap::capabilityFor($key)` to `add_menu_page()` and `add_submenu_page()` (`wp-admin/includes/plugin.php:1391`, `:1486`), so WordPress hides the entry from users without it. A key that is not in the map is a `LogicException` at registration. The registrar has no default capability: a page slug that is not registered is denied. The capability that WordPress enforces in the menu is a convenience; the decision is the gate's, on the page's requirement and the action's together (rule 23).

### CSRF: the nonce is the verifier

11. **`Middag\WordPress\Security\WpNonceVerifier` is the CSRF port, and `WP-004` owns it.** It extends `AbstractCsrfTokenVerifier` (`middag-php-framework:FW-021`): safe methods, the same-origin check and the "any candidate validates" rule are the framework's. The constructor is `__construct(HostComponentContextInterface $component, WpAuthenticator $authenticator)`, and `isRequestValid()` is overridden for one case, a stateless request, which is valid before the origin check (`WP-004`, rule 7, and its Deliberate exceptions). The origin rule is `WP-004` rule 13.

12. **The nonce action.** `wp_rest` on a REST request and `<componentName>:<tokenId>` on an admin or front request (`WP-004`, rules 3 to 5). REST ignores the route's token id because `wp_rest` is the action WordPress core verifies (`wp-includes/rest-api.php:1141`). The candidates are `X-WP-Nonce`, `_wpnonce` and the framework's (`WP-004`, rule 6).

13. **The nonce is bound to the login and the clock** (`wp-includes/pluggable.php:2468-2500`, `wp-includes/user.php:3631`): it stops validating when the user logs in again, when the user changes and after 24 hours at the latest. `WP-004` proves it (`WpNonceVerifierTest::aNonceStopsValidatingAfterANewLogin`, `::aNonceStopsValidatingForAnotherUser`, `::aNonceStopsValidatingAfter24Hours`).

14. **Stateless credentials: CSRF does not apply, capability does.** The gate reads nothing about it. The verifier asks `WpAuthenticator::isStateless()` for the same `Request` object, in step 3 of the same `decide()` call, and answers valid before the origin check for a stateless request (`WP-004`, rule 7).

    | Request | Stateless | CSRF |
    |---|---|---|
    | REST, application password validated by WordPress, no login cookie | yes | not applicable; the capability applies |
    | REST, `Authorization: Bearer` that the product's `bearerTokenCheck` confirms, no login cookie | yes | not applicable; the capability applies |
    | REST, `Authorization: Bearer` with no `bearerTokenCheck`, or one that answers false | no | nonce required (`wp_rest`) |
    | REST, any `Authorization` header with a user that another ambient credential resolved (SSO cookie, `REMOTE_USER`, client certificate, server Basic) | no | nonce required (`wp_rest`) |
    | A login cookie, with or without an `Authorization` header | no | nonce required |
    | Any admin or front request | no | nonce required |
    | Nobody logged in, with or without an `Authorization` header | no | nonce required (the nonce of the logged-out user) |

15. **A token that fails verification is a 403 with `csrf_token_mismatch`**, on every surface and every format (`middag-php-framework:FW-010`, `middag-php-framework:FW-021`). `wp_verify_nonce()` does not end the request.

### REST: one authorization model

16. **The permission callback is the gate.** `WpRestKernel::authorize(string $controllerClass, string $action, WP_REST_Request $request): true|WP_Error` converts the request with `WpRequestFactory::fromRestRequest()`, reads `AccessRequirementReader::forAction($controllerClass, $action)`, calls `AccessGate::decide()` and maps the outcome:

    | Outcome | Result | `WP_Error` code | `data` |
    |---|---|---|---|
    | `Granted` | `true` | | |
    | `LoginRequired` | `WP_Error` | `unauthorized` | `['status' => 401, 'error' => 'unauthorized']` |
    | `CapabilityDenied` | `WP_Error` | `forbidden` | `['status' => 403, 'error' => 'forbidden']` |
    | `CsrfRejected` | `WP_Error` | `csrf_token_mismatch` | `['status' => 403, 'error' => 'csrf_token_mismatch']` |

    The codes and statuses are `ErrorCode::resolve()`'s, so they equal the envelope the kernel renders. It decides on the converted `Request` that `handle()` reuses (rule 7). A 401 carries `WWW-Authenticate: Session` through a `rest_post_dispatch` filter that `WpRestKernel` registers (`class-wp-rest-server.php:462`). The callback throws nothing: a `Throwable` while reading requirements or deciding is logged at `critical` and answers `forbidden`. It has no side effect beyond logging, because WordPress calls it more than once for one request, also to build the `Allow` header (`wp-includes/rest-api.php:877-879`).
17. **`OPTIONS` is not a bypass.** WordPress answers `OPTIONS` before the route's callbacks run, on `rest_pre_dispatch` (`wp-includes/rest-api.php:256`, `:816`), so the permission callback never has to let a preflight through. For the `Allow` header the callback decides on the request's own method, and a method it refuses is left out of the header.
18. **The kernel decides again.** `WpRestKernel::handle()` runs the product's framework kernel, whose `RouteAccessListener` calls the same function with the same requirements on the same converted request (`WP-007`, rule 9). The two decisions are equal by construction. A disagreement is resolved by the later refusal: the listener's exception is rendered by the framework renderer. The permission callback exists because WordPress requires it and because it decides the status before the callback runs.
19. **One registration path.** `RestRouteRegistrar` and `RestRouteAttributeRegistrar` register every route through `WpRestKernel::registerRoute(string $apiNamespace, string $path, array $methods, string $controllerClass, string $action): void`, and nowhere else under `src/` is `register_rest_route()` or `permission_callback` written. `registerRoute()` never takes a permission callback from a controller.
    - `RestControllerInterface` declares `routes(): list<RestRoute>`, and `final readonly class RestRoute` (`@api`) is `__construct(public string $path, public string $method, public string $action)`. A controller never calls `register_rest_route()`. The method `registerRoutes(string $namespace): void`, the base's `route()` helper, `permissionCheck()`, `adminPermissionCheck()` and `publicPermissionCheck()` are not part of the package.
    - Both registrars read `#[Auth]` through the reader and the gate, and neither refuses it.
    - `registerRoute()` reads the requirements first. When login is required (declared, or `Undeclared` under `RequireLogin`) and no `AuthenticatorInterface` is bound, or when a capability is declared and no `CapabilityCheckerInterface` is bound, it throws a `LogicException` that names the namespace, the path, the controller and the action, and registers nothing. The boot check of `AccessConfigurationPass` finds the same fact at the compile (`middag-php-framework:FW-020`), so for a composed product the registration throw is a second guard. `#[Auth(login: true)]` without an authenticator therefore never answers 200.
    - A `#[Middleware]` on a REST action runs through the framework's route middleware listener; the WordPress-native middleware contract is not part of the package.

### Public (front) routes

20. **`PublicRouteRegistrar::addRoute(string $name, string $path, string $controller, string $method, array $requirements, array $methods): void`** has the shape of the common router surface (`middag-php-framework:FW-024`). It registers the route in the `WpRouter` collection, so the kernel matches it, enforces `$methods`, extracts captures into `attributes` and decides access with the gate. `$path` is a Symfony path (`/orders/{id}`), `$requirements` maps a capture to its regex, and `$methods` must not be empty: an empty list is an `InvalidArgumentException`, so a method is always declared. A call after `register()` is a `LogicException`: routes are bound at boot.
21. **The rewrite rule will be only a trigger, and a query variable will never select a route (planned).** This rule is not coded yet: today `register()` adds the product's own rewrite regex per route, and `dispatch()` still selects the route from `get_query_var()` (`src/Http/Routing/PublicRouteRegistrar.php:121`) and runs its handler, which is the gap the context describes; the test rows below are planned. The target: `register()` will derive one rewrite regex per route from the path and the requirements, with non-capturing groups, and a target `index.php?<queryVar>=<name>` (`wp-includes/rewrite.php:140`). `dispatch()` will keep running on `template_redirect`, called by `Kernel::handle()` only (coded, WP-011), and will act only when `$wp->matched_rule` equals that route's regex (`class-wp.php:262`) and the exact key of the product's query variable is present in `parse_str($wp->matched_query)`, never in `query_vars`, which the client can fill (WP-011, "Serving product"). Two products with the same regex will therefore never both act. It will build the request for the path `$wp->request` (`class-wp.php:31`, `:217`) and hand it to the kernel, which will match the Symfony route on that path. No capture and no route name will be read from `get_query_var()` or from `$_GET` and `$_POST`. A request that carries `?<queryVar>=<name>` without the rule having matched will fall through to WordPress and answer its own 404.
    - **Flush (planned).** `register()` will store a fingerprint of the product's rules in the option `<component>_rewrite_fingerprint` and call `flush_rewrite_rules(false)` (`wp-includes/rewrite.php:278`) when the stored fingerprint differs, or when one of the product's regexes is missing from the `rewrite_rules` option (an autoloaded option, read with no query): on the first `init` after activation, after an update that changes the routes, and after a flush of the site that ran without the product's rules (a failed boot, WP-CLI with `--skip-plugins`). WordPress defers a flush called before `wp_loaded` to that action (`wp-includes/class-wp-rewrite.php:1876-1881`), so every plugin's rules will be in it. The kernel side is coded: `Kernel::activate()` deletes the option, and `Kernel::deactivate()` deletes the option and `rewrite_rules`, so WordPress rebuilds its rules without the product's (`WP-011`). Today `register()` neither stores the fingerprint nor flushes; `flushRules()` is driven from the plugin lifecycle.
    - **Plain permalinks.** With an empty `permalink_structure` WordPress matches no rewrite rule, so no front route is served and the request answers WordPress's own 404. A `Middag\WordPress\Diagnostics\PermalinkStructureCheck` will report it in the boot report and in `doctor` when the product has front routes (planned; the check does not exist yet).
22. **Access of a public route is the controller's declaration.** The registrar has no access parameter. A controller with no `#[Auth]` requires login. A controller with `#[Auth(login: false)]` in its concrete body is public. A public route handles any method it declares and, for an unsafe method, needs the nonce or `#[Csrf(disabled: true)]` (rule 6). The nonce of a logged-out visitor is not a secret (`wp_create_nonce()` hashes user id 0 and an empty session token, `pluggable.php:2531-2545`, `nonce_user_logged_out`): for an anonymous caller it proves that the request passed the same-origin check and that the client fetched a page of the site, and it protects no session, because there is none. The product that wants a form that anonymous visitors submit declares the route with `#[Csrf(disabled: true)]` and its own protection (a captcha, a signature).

### Admin pages

23. **An admin page request is decided by the gate of the kernel.** `AdminRouteRegistrar` builds the request once (`WP-007`) and hands it to the kernel. The registrar's own capability and nonce code (`userCanAccess()`, `passesCsrf()`, `declaredNonce()`, `rejectCsrf()`) is not part of the class.
    - **Page and action together.** Every admin route carries the requirement of its page (login and the page's mapped key, or the main page's for a `SubMenuPage` with a null key) in addition to its action's own `#[Auth]`, on the matched route as on the fallback, so the gate decides both in one `decide()` call. A request that matches no route runs the registrar's fallback after one gate decision on the page's requirement.
    - **Scope of the early entry.** `AdminRouteRegistrar::handleEarlyRequest()` acts only when `$pagenow` is `admin.php` and the `page` query value is a slug this product registered. WordPress fires `admin_init` also in `admin-post.php` and `admin-ajax.php`, before any login check (`wp-admin/admin-post.php:27`, `wp-admin/admin-ajax.php:45`); there, and in every other admin script, the early entry does nothing, and a `page=<slug>` sent to them never reaches a route.
    - A mutating request carries the nonce `<componentName>:middag` shared as the prop `csrfToken`, or the one of the route's `#[Csrf(id: ...)]`.
    - **Settings screens.** `Settings\SettingsPageRegistrar::register(string $page, string $optionGroup, array $tabs, string $capabilityKey): void` takes a domain key with no default, maps it through `WpCapabilityMap` (an unmapped key is a `LogicException` at registration), passes the mapped capability to the menu, and adds the `option_page_capability_<optionGroup>` filter that returns it, so WordPress's own `options.php` save checks the product's capability instead of `manage_options`. Its page callback calls `WpCallbackGate::enforce()` with `['GET', 'HEAD']` on its named domain action before it renders.

### Callbacks outside the kernel

24. **The table is closed, and this is the one copy.** A WordPress callback that does not enter through the kernel is in one of two classes. A callback that is not in the table is a user callback. `WP-011` and `WP-013` refer to this table.

    | Class | Callbacks | Rule |
    |---|---|---|
    | User | admin menu page callbacks and Settings screens (`add_menu_page()`); `admin_post_{action}` and `admin_post_nopriv_{action}` handlers (`wp-admin/admin-post.php:36`, `:58`, `:82`); `wp_ajax_{action}` and `wp_ajax_nopriv_{action}` handlers (`wp-admin/admin-ajax.php:178-207`); shortcodes (`wp-includes/shortcodes.php:63`, `:243`); a block's `render_callback`; `register_rest_field()` get and update callbacks; a meta `auth_callback`; `heartbeat_received` and `heartbeat_nopriv_received`; privacy exporters and erasers; REST routes; front page routes; any other action or filter that returns domain data or changes state from request input (`the_content`, `init` form handlers, `pre_get_posts`, `rest_prepare_*`, `wp_head`) | Calls `AccessGate::decide()` on a named domain action and runs its body only on `Granted`. A callback that enters the kernel with a `Request` (an admin page, a public route, a REST route through `WpRestKernel::handle()`) is decided by the kernel's listener and calls nothing else. A REST route is decided by its permission callback (rule 16) and by the kernel's listener. |
    | System | WP-Cron events (`wp-includes/cron.php:990`, `:234`) and Action Scheduler actions; WP-CLI commands; activation, deactivation and uninstall (`wp-includes/plugin.php:879`, `:902`, `:933`, `wp-admin/includes/plugin.php:1302`); the schema upgrade on `plugins_loaded`; the session hooks of `WP-013` (`wp_login`, `set_logged_in_cookie`, `wp_logout`); domain hooks that another user's action fires (`save_post`, `profile_update`, `deleted_user`) | Reads no request input and is not gated: no `$_GET`, `$_POST`, `$_REQUEST`, `$_COOKIE`, `$_FILES`, `$_SERVER` request header or `php://input`. **It does not read the current user either**: WP-Cron and the Action Scheduler runner can run with any current user, and a domain hook fires for the user who acted, not for the product. A domain hook acts on the arguments the hook passes. The messenger task sets the user of its message itself (`WP-010` rule 11). The one sanctioned request read is `WpSessionStorage::destroyLoggedIn()` on `wp_logout`, which obtains the session token through `wp_get_session_token()` (`wp-includes/user.php:3631`); it feeds no decision and is a Deliberate exception. |

25. **How a user callback decides.** `Middag\WordPress\Security\WpCallbackGate` is `final readonly`, `@api`, and public through `middag.host_entry`. This is its one signature:

    ```php
    public function __construct(AccessGate $gate, AccessRequirementReader $reader, WpRequestFactory $requests, WpNonceVerifier $nonces, ?LoggerInterface $logger = null);
    /** @param list<string> $methods the HTTP methods the callback accepts */
    public function decide(object|string $controller, string $action, WpSurface $surface, array $methods, bool $nonceOnSafeMethod = false): AccessOutcome;
    public function enforce(object|string $controller, string $action, WpSurface $surface, array $methods, bool $nonceOnSafeMethod = false): void;
    public function isGranted(object|string $controller, string $action, WpSurface $surface): bool;
    ```

    - It builds the request with `WpRequestFactory::fromGlobals($surface)` (`WP-007`), reads the requirements of the named action and calls `AccessGate::decide()`.
    - **Login is not enough here either.** A requirement that is not public and declares no capability is refused with `LogicException` that names the class and the action, at every call. `WpAccessPass` (rule 4) finds these actions by attribute: a method that carries `#[Auth]` on a class tagged `middag.host_entry` is a user-callback action and is checked; a class without `#[Auth]` on the class or any method (a system callback such as a task service) is not read. A user-callback action that forgets `#[Auth]` is caught at run time by this refusal, which stays the guarantee.
    - **Methods.** `decide()` and `enforce()` take the list of methods the callback accepts, required for `admin_post_*`, `wp_ajax_*`, menu and Settings callbacks: WordPress fires those for any method (`admin-post.php:29`). A request whose real method is not in the list is refused before the gate: `enforce()` ends it with `wp_die()` and status 405, `decide()` returns `CsrfRejected`. A callback that changes state accepts `['POST']`.
    - **A nonce on a safe method.** CSRF does not apply to GET (`WP-004`, rule 2). A callback that must act on a GET link, WordPress's own pattern for action links, passes `nonceOnSafeMethod: true`: the gate then requires the `_wpnonce` of `<componentName>:<tokenId>` on that GET too, and the product builds the link with `WpNonceVerifier::actionUrl(string $url, string $tokenId): string` (over `wp_nonce_url()`, `wp-includes/functions.php:1868`, through `SecuritySupport`).
    - `isGranted()` serves a callback that only returns a value and changes nothing (a shortcode returns `''`, a filter returns its input unchanged, a block render returns `''`). It decides login and capability and does not run the CSRF step, because the callback changes nothing and may render on a page that received another form's POST; a callback that changes state uses `enforce()`.
    - `enforce()` serves a callback that has no empty value: it ends the request through `wp_die()` (`wp-includes/functions.php:3769`) with 401 for `LoginRequired`, 405 for a method outside the list and 403 for the rest, and returns on `Granted`.
    - A callback with no named domain action has nothing to decide and is refused by review: the action is the unit that carries `#[Auth]`.
26. **Entry points call one class.** The plugin main file, `uninstall.php` and the lifecycle hooks call the product kernel's static entries (`WP-011`). They hold no access code (`EntryPointsHoldNoAccessCodeTest`).

### Route access report

27. **The report lists the routes whose access changed.** The library ships no second report. `Middag\WordPress\Http\Routing\WpRouteAccessReport` is `final readonly`, `@api`:

    ```php
    public function __construct(WpRouter $router, RestRouteRegistrar $imperative, RestRouteAttributeRegistrar $attribute, AccessRequirementReader $reader);
    /** @return list<RouteAccessRow> */
    public function rows(): array;
    ```

    `rows()` merges the admin and front routes of the router and the REST routes of both registrars into one `RouteCollection`, with the names prefixed `admin:`, `front:` and `rest:`, and returns `RouteAccessReport::fromRoutes($routes, $reader, true, true)` (`middag-php-framework:FW-020`). With `symfony/console` installed a product runs `middag:routes:access --changed --format=json` over the same collection; `--changed` lists every route whose source is `default`, which is every route that requires login only because an authenticator is bound, and `--strict` fails the build for any of them and prints each `csrf` state `exempt`. A product commits the JSON and diffs it in CI before it adopts the gate and at every release.

### Conformance

28. **The framework's kit runs against the WordPress kernel and against the REST permission callback.** The WordPress suite has three classes:
    - `WpKernelAccessConformanceTest extends AccessConformanceTestCase` builds its gate from the container that the fixture product kernel compiles, so the kit exercises the wired ports and not a hand-built gate. Its `actAsUser()` creates a user and grants the mapped capabilities, its `request()` builds an admin request with a valid or an invalid nonce.
    - `WpRestAccessConformanceTest extends AccessConformanceTestCase` runs the same clauses with a `request()` that builds a REST request: a valid token is the `wp_rest` nonce in `X-WP-Nonce`.
    - `WpRestPermissionCallbackAgreesWithTheGateTest` runs each scenario of the kit through `WpRestKernel::authorize()` and asserts that the result is the mapping of rule 16 applied to `AccessGate::decide()`.

    `RestNonceTest` proves the REST nonce and credential rules of rules 12 to 14, and `WP-004` lists the tests of the verifier itself.

## Symfony reference

Versions checked: `symfony/security-http` 7.4 v7.4.24 and 8.1 v8.1.12; `symfony/security-core` v7.4.25 and v8.1.13; `symfony/security-csrf` v7.4.25 and v8.1.0; `symfony/http-kernel` and `symfony/http-foundation` v7.4.25 and v8.1.13. Every line below was opened in the package: the 7.4 lines in the 7.4.25 tree of the framework's kernel worktree, the 8.1 lines in the v8.1.13 tree, not in the older 8.1.5 checkout of the framework repository, where line numbers differ. "Same" means the same line on both lines.

| Behaviour | Symfony 7.4 | Symfony 8.1 |
|---|---|---|
| `#[IsGranted]` is a repeatable class and method attribute | `security-http Attribute/IsGranted.php:25` | same |
| The access check runs on `kernel.controller_arguments` at priority 20, after argument resolution | `security-http EventListener/IsGrantedAttributeListener.php:40`, `:91-93` | `IsGrantedAttributeListener.php:55`, `:110` |
| A refusal is an `AccessDeniedException` with a code | `IsGrantedAttributeListener.php:81` | `IsGrantedAttributeListener.php:101` |
| The checker is a port | `security-core Authorization/AuthorizationCheckerInterface.php:27` | same |
| Public access is a marker, not a default | `security-http Firewall/AccessListener.php:45` | same |
| `#[IsCsrfTokenValid]` is a per-route attribute | `security-http Attribute/IsCsrfTokenValid.php:17` | `IsCsrfTokenValid.php:18` |
| The token manager: `getToken()`, `isTokenValid()` | `security-csrf CsrfTokenManager.php:66`, `:95` | same |
| The same-origin logic and its `Sec-Fetch-Site`, `Origin` and `Referer` check | `security-csrf SameOriginCsrfTokenManager.php:58`, `:236` | `SameOriginCsrfTokenManager.php:58`, `:261` |
| The gate runs on `kernel.controller`, before arguments | `http-kernel HttpKernel.php:183`, `:187` | `HttpKernel.php:187`, `:191` |
| `Request::isMethodSafe()` and `getRealMethod()` | `http-foundation Request.php:1516`, `:1311` | `Request.php:1509`, `:1311` |
| A port injected with `NULL_ON_INVALID_REFERENCE` is kept by the container | `dependency-injection ContainerInterface.php:29` | same |

WordPress 6.9.4 host references (paths under the WordPress root):

| Behaviour | Reference |
|---|---|
| `rest_authentication_errors` runs before dispatch; cookie and application-password handlers hook it | `wp-includes/rest-api/class-wp-rest-server.php:172-197`, `:436`; `wp-includes/default-filters.php:338-341` |
| `rest_cookie_check_errors()`: nonce from `$_REQUEST['_wpnonce']` or `HTTP_X_WP_NONCE`; no nonce means user 0; an invalid nonce is `rest_cookie_invalid_nonce`; skipped when a non-cookie credential logged the user in | `wp-includes/rest-api.php:1109-1150`, `:1120`, `:1130-1145` |
| `rest_cookie_collect_status()`, the application-password status | `wp-includes/rest-api.php:1164-1175`, `:1189`, `:1210` |
| `rest_application_password_check_errors()` returns the recorded application-password `WP_Error`; `rest_cookie_invalid_nonce` | `wp-includes/rest-api.php:1227-1243`, `:1145` |
| The `WP_Error` codes of authentication: `invalid_username`, `invalid_email`, `application_passwords_disabled`, `application_passwords_disabled_for_user`, `incorrect_password` | `wp-includes/user.php:415-431`, `:503` |
| The login cookie names | `wp-includes/default-constants.php:275-290` |
| `home_url()`, `site_url()` | `wp-includes/link-template.php:3441`, `:3513` |
| `wp_validate_application_password()` reads `PHP_AUTH_USER` and `PHP_AUTH_PW` | `wp-includes/user.php:521-540` |
| `register_rest_route()` requires a `permission_callback` | `wp-includes/rest-api.php:34`, `:122-129` |
| The permission callback runs before the route callback; `false` becomes `rest_forbidden` | `class-wp-rest-server.php:1258-1271` |
| The status of `rest_forbidden` | `wp-includes/rest-api.php:1417-1419` |
| The permission callback is also called for the `Allow` header | `wp-includes/rest-api.php:862`, `:877-879` |
| `OPTIONS` is answered on `rest_pre_dispatch` | `wp-includes/rest-api.php:256`, `:816` |
| `rest_post_dispatch` | `class-wp-rest-server.php:462` |
| `wp_verify_nonce()`, `wp_create_nonce()`, `wp_nonce_tick()` bind a nonce to the action, the user id and the session token | `wp-includes/pluggable.php:2468-2500`, `:2531-2545`, `:2438` |
| `wp_get_session_token()` reads the `logged_in` cookie | `wp-includes/user.php:3631` |
| `check_admin_referer()`, `check_ajax_referer()` end the request on failure | `wp-includes/pluggable.php:1368`, `:1413` |
| `is_user_logged_in()`, `get_current_user_id()`, `is_user_member_of_blog()` | `wp-includes/pluggable.php:1258`; `wp-includes/user.php:726`, `:1162` |
| `current_user_can()`, `user_can()`, `map_meta_cap()`, `WP_User::has_cap()` | `wp-includes/capabilities.php:913`, `:1010`, `:45`; `wp-includes/class-wp-user.php:784` |
| `wp_login_url()`; `wp_logout()` | `wp-includes/general-template.php:446`; `wp-includes/pluggable.php:740` |
| `add_menu_page()`, `add_submenu_page()` | `wp-admin/includes/plugin.php:1391`, `:1486` |
| A public query variable is read from `$_POST`, then `$_GET`, then the rewrite match | `wp-includes/class-wp.php:319-336` |
| `$wp->request` and `$wp->matched_rule` | `wp-includes/class-wp.php:31`, `:68`, `:217`, `:262` |
| `add_rewrite_rule()` | `wp-includes/rewrite.php:140` |
| `admin-post.php`, `admin-ajax.php` split on `is_user_logged_in()` | `wp-admin/admin-post.php:36`, `:58`, `:82`; `wp-admin/admin-ajax.php:178-207` |
| Shortcodes | `wp-includes/shortcodes.php:63`, `:243` |
| WP-Cron | `wp-includes/cron.php:990`, `:234` |
| Activation, deactivation and uninstall hooks | `wp-includes/plugin.php:879`, `:902`, `:933`; `wp-admin/includes/plugin.php:1302` |
| `wp_die()` | `wp-includes/functions.php:3769` |
| `rest_get_authenticated_app_password()`; the core test that a non-cookie credential logged the user in | `wp-includes/rest-api.php:1210`; `:1120` |
| `wp_is_serving_rest_request()` | `wp-includes/functions.php:4801` |
| `admin_init` fires in `admin-post.php` and `admin-ajax.php` before any login check; the action is read from `$_REQUEST` for any method | `wp-admin/admin-post.php:27`, `:29`; `wp-admin/admin-ajax.php:45` |
| `wp_nonce_url()` | `wp-includes/functions.php:1868` |
| `option_page_capability_{$option_page}` in the Settings save | `wp-admin/options.php:46` |
| `flush_rewrite_rules()`; empty `rewrite_rules` are rebuilt | `wp-includes/rewrite.php:278`; `wp-includes/class-wp-rewrite.php:1493-1497` |
| Plugins can add application-password error codes | `wp-includes/user.php:478` |

Action Scheduler is a separate package (`woocommerce/action-scheduler`); its functions `as_enqueue_async_action()`, `as_schedule_single_action()` and `as_schedule_cron_action()` are named without line numbers.

## Deliberate exceptions

| Exception | Reason |
|---|---|
| The REST route is decided twice: by the permission callback and by the kernel's listener. | WordPress requires a permission callback and decides the status code and the `Allow` header from it. The kernel's listener is the single place that protects a controller that runs through the shared kernel. Both call `AccessGate::decide()` on the same converted request, so the decisions are equal by construction. |
| A stateless REST request (a non-cookie credential that WordPress validated, no login cookie) is exempt from the nonce and from the origin check. | The framework owns `isRequestValid()` once for every host and has no seam to skip the origin step, so `WpNonceVerifier` overrides it for that one case (`WP-004`, Deliberate exceptions). An application password is HTTP Basic, and a browser re-sends Basic on its own only after the user typed it into the browser's native dialog; a bearer token is never re-sent by a browser. WordPress core accepts the same risk when it skips its nonce check for a non-cookie credential (`rest-api.php:1120`). A browser client of another origin that holds the credential is accepted on the capability alone. Every other request goes through the framework method unchanged. |
| A route that requires login and declares no capability fails the compile. | Any visitor can register as a subscriber or become a WooCommerce customer, so "logged in" is not an authorization on WordPress. The framework accepts a login-only route; this adapter does not. |
| A system callback does not read the current user. | WP-Cron and the Action Scheduler runner run with whatever user the request had, and a domain hook fires for the user who acted. |
| The session-token read in `WpSessionStorage::destroyLoggedIn()` is a request-bound read inside a system callback. | `wp_logout` and `wp_login` fire with no request object, and the session to destroy is named by the login cookie through `wp_get_session_token()` (`wp-includes/user.php:3631`). It is the single sanctioned read, it feeds no access decision, and `HostCallbackTableTest` allows no other. |
| `WpAuthenticator::check()` raises on a host error code outside the closed list. | A code that the list does not name is an unknown host state. Treating it as "not authenticated" would hide it: it surfaces as a logged 403 on REST and a 500 elsewhere. |
| REST ignores the route's `#[Csrf(id: ...)]` and checks `wp_rest`. | `wp_rest` is the one action that core verifies and that a REST client holds. A per-route REST token would need a second delivery channel. |
| The nonce of a logged-out visitor is accepted as a CSRF token. | It is not a secret, and it protects no session. Keeping the check applies the same-origin step and keeps one rule for every caller. A route that must accept anonymous submissions opts out explicitly. |
| The nonce action is `<componentName>:<tokenId>` and not the bare token id. | The default id `middag` is the same for every plugin. A bare id would make one plugin's nonce valid for another plugin in the same request. |
| `WpCapabilityMap` has an `$objectScoped` list, and `WpCapabilityChecker` resolves the object id by the order of `WP-005`, not by `scope()`. | WordPress has no context levels. A meta capability takes an object id, and `#[Auth(capabilities: [...], instanceId: 123)]` without a `context` is its normal form. `scope()` refuses an instance id without a level. The key's declaration in the map is the explicit statement that this capability takes an object id. |
| `enforce()` ends the request with `wp_die()`. | `admin-post.php` and `admin-ajax.php` handlers have no response to return, and `wp_die()` picks the format for the request type. |
| The permission callback is not a decision about the object of the route. | A capability that needs the object (an order id in the path) is declared with `instanceId` and read from the declaration. An authorization that needs the loaded entity is written in the action. |

## Tests that prove it

Test classes live under `tests/` of `middag-io/wordpress`.

| Clause | Test | State |
|---|---|---|
| No class other than the framework gate decides login, capability or CSRF; the listener is at priority 128 | tests/Architecture/NoSecondGateTest::onlyTheFrameworkGateDecidesAccess, tests/Http/KernelListenerOrderTest::gateRunsFirstOnKernelController | planned |
| The classes and parallel contracts named in rule 1 do not exist | tests/Architecture/NoParallelAuthenticationTest::noRequestAuthenticatorNoWpHttpKernelNoNonceAttributeNoCsrfGuard | planned |
| The compiled gate decides with `WpAuthenticator`, `WpCapabilityChecker` and `WpNonceVerifier` under `AccessDefault::RequireLogin`, and `middag.listener.route_access` is the framework's listener on that gate; a container without the authenticator, the checker or the verifier fails its boot; a product pass between the binding and the framework's access configuration that removes the authenticator alias, a product that binds or decorates another CSRF verifier, a later pass that sets the default to `Public`, a product pass last in `TYPE_BEFORE_REMOVING`, in `TYPE_REMOVE` or in `TYPE_AFTER_REMOVING` that swaps the verifier or drops the authenticator, and a pass that unpublishes the gate, points the listener at another gate, removes the listener or unregisters it fail the boot (`WpAccessCheck::verify()` after `compile()`); a failed check writes no dump, and the warm container decides with the same ports | tests/Runtime/WpBootstrapAccessCompositionTest::theCompiledGateDecidesWithTheThreeWordPressPorts, ::theAccessListenerIsTheFrameworksOnTheCompiledGate, ::withoutTheAuthenticatorTheBootFails, ::withoutTheCapabilityCheckerTheBootFails, ::withoutTheCsrfVerifierTheBootFails, ::aProductPassBeforeTheFrameworkAccessConfigurationCannotRemoveTheAuthenticator, ::aProductCannotBindAnAlwaysValidCsrfVerifier, ::aProductCannotDecorateTheCsrfVerifier, ::aProductPassAfterTheFrameworkAccessConfigurationCannotMakeTheDefaultPublic, ::aProductPassLastInBeforeRemovingCannotSwapTheCsrfVerifier, ::aProductRemovePassCannotDropTheAuthenticator, ::aProductPassAfterRemovingCannotSwapTheCsrfVerifier, ::aProductPassAfterRemovingCannotDropTheAuthenticator, ::aProductPassAfterRemovingCannotMakeTheDefaultPublic, ::aProductPassCannotUnpublishTheGate, ::aProductPassCannotPointTheListenerAtAnotherGate, ::aProductPassCannotRemoveTheListener, ::aProductPassCannotUnregisterTheListener; tests/Runtime/ContainerDumpAccessCheckTest::aBuildThatFailsTheCheckWritesNoDump; tests/Runtime/ContainerDumpGuardTest::aWarmBootRunsTheDumpedClass | coded |
| The event dispatcher, `http_kernel` and the reserved range: a dispatcher call other than `addListener` or `addSubscriber` in any letter case, a replaced or factory-built dispatcher or kernel, another kernel dispatcher, a missing, repointed or redefined `HttpKernelInterface` alias, a product listener or subscriber in the reserved range of `kernel.controller`, and an `addListener`/`addSubscriber` call or a constructor of the gate, the access listener or `http_kernel` whose arguments are not a positional list (named key, integer gap, reordered keys, one value too many) fail the boot; a product listener below the range and the same calls in another letter case boot | tests/Runtime/WpBootstrapAccessCompositionTest::aProductPassAfterRemovingCannotRemoveTheListener, ::aProductPassAfterRemovingCannotRemoveTheListenerThroughAnAlias, ::aProductPassAfterRemovingCannotRemoveTheListenerAsASubscriber, ::aProductPassAfterRemovingCannotRemoveTheListenerByALowercaseCall, ::aProductPassAfterRemovingCannotRemoveTheListenerThroughAFactoryBuiltId, ::aProductPassAfterRemovingCannotMakeTheEventDispatcherCallAnyOtherMethod, ::aProductPassAfterRemovingCannotAddAListenerInTheReservedRangeByAMixedCaseCall, ::aProductPassAfterRemovingCannotAddASubscriberInTheReservedRangeByALowercaseCall, ::aProductPassAfterRemovingCannotReplaceTheEventDispatcher, ::aProductPassAfterRemovingCannotBuildTheEventDispatcherByAFactory, ::aProductPassAfterRemovingCannotReplaceTheHttpKernel, ::aProductPassAfterRemovingCannotGiveTheHttpKernelAnotherDispatcher, ::aProductPassAfterRemovingCannotPointTheKernelAliasAtAnotherKernel, ::aProductPassAfterRemovingCannotReplaceTheKernelAliasByADefinition, ::aProductPassAfterRemovingCannotRemoveTheKernelAlias, ::theKernelAliasNamesTheHttpKernel, ::aProductPassAfterRemovingCannotAddAListenerInTheReservedRange, ::aProductPassAfterRemovingCannotAddASubscriberInTheReservedRange, ::aProductPassAfterRemovingCannotAddAListenerWithUnlistedArguments, ::aProductPassAfterRemovingCannotAddASubscriberWithUnlistedArguments, ::theAccessListenerRegisteredByNamedArgumentsFailsTheBoot, ::aProductPassAfterRemovingCannotRewriteAccessConstructorArgumentsOutOfAList, ::aProductListenerBelowTheReservedRangeBoots, ::theDispatcherCallsAreReadInAnyLetterCase | coded |
| `WpBootstrap::configure()` binds `WpCallbackGate` and `WpAccessPass`; no other authenticator can be bound | tests/Runtime/WpBootstrapAccessTest::configureBindsEveryAccessPort, ::theAuthenticatorIsNotReplaceable | planned |
| A route that requires login and declares no capability fails the compile on every surface, and names the route | tests/Http/DependencyInjection/WpAccessPassTest::aLoginOnlyRouteFailsTheCompile, ::thePageRequirementCountsForAnAdminRoute | planned |
| A callback action that requires login without a capability fails the compile and is refused at run time; a subscriber on `admin-post.php?action=<handler>` with such an action executes nothing | tests/Http/DependencyInjection/WpAccessPassTest::aLoginOnlyCallbackActionFailsTheCompile, ::aSystemCallbackClassWithoutAuthIsNotRead, tests/Security/WpCallbackGateTest::aLoginOnlyRequirementIsRefused, tests/Admin/SubscriberAccessTest::aSubscriberOnALoginOnlyHandlerExecutesNothing | planned |
| An application password without a nonce passes the permission callback and the kernel's listener with the same outcome | tests/Conformance/WpRestPermissionCallbackAgreesWithTheGateTest::aStatelessRequestIsGrantedByBoth | planned |
| `isGranted()` decides login and capability and runs no CSRF step | tests/Security/WpCallbackGateTest::isGrantedRunsNoCsrfStep | planned |
| A subscriber reaches no product route: a 403 on `admin.php?page=<slug>` without the capability, and nothing at all through `admin-post.php` or `admin-ajax.php` with `page=<slug>` | tests/Admin/SubscriberAccessTest::aSubscriberWithoutTheCapabilityGets403OnAdminPhp, ::aSubscriberOnAdminPostWithThePageSlugNeverReachesTheRoute, ::aSubscriberOnAdminAjaxWithThePageSlugNeverReachesTheRoute | planned |
| A composition that drops a port fails the boot and names the route and the controller | tests/Http/DependencyInjection/BootFailsOnMissingPortTest::theBootNamesTheRouteAndTheController | planned |
| A route with no `#[Auth]` requires login on a page, a REST and a public route | tests/Http/AccessDefaultMatrixTest::everySurfaceRequiresLoginByDefault | planned |
| `#[Auth(login: false)]` counts only in the concrete controller body; an opt-out on an ancestor, in a trait or inherited is ignored | tests/Http/PublicOptOutTest::onlyTheConcreteBodyOptsOut, ::anAncestorTraitOrInheritedOptOutIsIgnored | planned |
| `#[Auth]` on an interface is a `LogicException` | tests/Http/PublicOptOutTest::authOnAnInterfaceIsRefused | planned |
| No registrar parameter, constant or filter makes a route public | tests/Architecture/NoPublicRouteWithoutAttributeTest::onlyTheAttributeMakesARoutePublic | planned |
| A public route is not exempt from CSRF unless it declares `#[Csrf(disabled: true)]`; `--strict` lists the exempt routes | tests/Http/PublicRouteCsrfTest::aPublicPostNeedsTheNonceOrTheOptOut, tests/Http/Routing/WpRouteAccessReportTest::strictListsEveryExemptRoute | planned |
| `WpAuthenticator` implements the framework interface, with `id(): ?int` and `user(): ?array` | tests/Http/Auth/WpAuthenticatorTest::implementsTheFrameworkInterface, ::idIsNullForAnonymous, ::userHasNoSecretField | coded |
| `check()` is true only for a real logged-in user; user 0 is not authenticated | tests/Http/Auth/WpAuthenticatorTest::checkIsTrueOnlyForARealUser, ::theLoggedOutUserIsNotAuthenticated | coded |
| On multisite a user who is not a member of the site is not authenticated, a network super admin is | tests/Http/Auth/WpAuthenticatorTest::aNonMemberIsNotAuthenticatedOnMultisite, ::aSuperAdminIs | coded |
| `login()` and `logout()` throw and `loginPath()` is the full login URL | tests/Http/Auth/WpAuthenticatorTest::loginAndLogoutThrow, ::loginPathIsTheLoginUrl | coded |
| The authenticator reads the user WordPress resolved and never calls `wp_set_current_user()` | tests/Http/Auth/WpAuthenticatorTest::readsTheResolvedUserAndNeverSetsOne | planned |
| `check()` is false for the closed list of host error codes and throws for any other code: a logged 403 on REST, a 500 on an admin or front request | tests/Http/Auth/WpAuthenticatorTest::eachListedHostErrorCodeIsNotAuthenticated, ::anyOtherHostErrorCodeThrows, tests/Http/WpRestKernelAuthorizeTest::anUnlistedHostErrorCodeIsALogged403, tests/Http/AdminUnlistedHostErrorTest::anUnlistedHostErrorCodeIs500 | planned |
| `isStateless()` is computed once per process from WordPress's state and the physical request: true only for a REST request with a validated application password, or a bearer token the product's `bearerTokenCheck` confirms, and no login cookie; the same answer for every `Request` the factory built (permission callback, listener, batch item, REST sub-request); false for an admin or front request, for an anonymous request, for a `Request` the factory did not build, and for a user resolved by another ambient credential with any `Authorization` header | tests/Http/Auth/WpAuthenticatorStatelessTest::anApplicationPasswordWithoutCookieIsStateless, ::aBearerNeedsTheProductCheck, ::aForgedBearerWithAnAmbientCredentialIsCookieBased, ::theVerdictIsTheSameInThePermissionCallbackAndTheListener, ::aBatchItemWithAnApplicationPasswordIsStateless, ::aRequestTheFactoryDidNotBuildIsNotStateless, ::aHeaderAloneIsNeverStateless, ::anAmbientCredentialWithAHeaderIsCookieBased, ::adminAndFrontAreNeverStateless, ::anonymousIsNeverStateless, ::aLoginCookieWithAHeaderIsCookieBased, ::theVerdictIgnoresTheRequestObject | planned |
| The nonce stops validating after a new login, a change of user and 24 hours (proved in `WP-004`) | tests/Security/WpNonceVerifierTest::aNonceStopsValidatingAfterANewLogin, ::aNonceStopsValidatingForAnotherUser, ::aNonceStopsValidatingAfter24Hours | planned |
| `WpCapabilityMap` is a bijection onto the plugin's own capabilities and refuses a core or WooCommerce capability | tests/Security/WpCapabilityMapTest::aMapIsABijectionOntoTheOwnCapabilities, ::aCoreCapabilityIsRefused, ::aWooCommerceCapabilityIsRefused, ::aDuplicateValueIsRefused | planned |
| `CapabilityRegistrar::declared()` returns the distinct normalized names | tests/Security/CapabilityRegistrarTest::declaredReturnsTheDistinctNames | planned |
| `WpCapabilityChecker` denies an unmapped key, a scope other than system/0 on a key that is not object-scoped, and an invalid object id | tests/Security/WpCapabilityCheckerTest::anUnmappedKeyIsDenied, ::aNonSystemScopeIsDeniedUnlessObjectScoped, ::anInvalidObjectIdIsDenied | coded |
| An object-scoped key resolves the object id by the order of `WP-005`; 0 is a global check | tests/Security/WpCapabilityCheckerTest::objectIdFollowsTheOrderOfWp005, ::zeroIsAGlobalCheck | coded |
| The checker never throws; a throwing definition is logged and denied | tests/Security/WpCapabilityCheckerTest::neverThrowsAndLogsTheFailure | coded |
| A multisite super admin passes an existing capability and `do_not_allow` grants nothing | tests/Security/WpCapabilityCheckerTest::superAdminPassesExistingCapabilitiesOnly | planned |
| The menu receives the mapped capability; an unmapped key fails the registration; there is no default capability | tests/Admin/AdminRouteRegistrarTest::menuReceivesTheMappedCapability, ::anUnmappedKeyFailsTheRegistration, ::anUnregisteredPageIsDenied | planned |
| `MenuPage` and `SubMenuPage` carry a capability key; a null sub-page key is the main page's | tests/Admin/MenuPageTest::carriesACapabilityKey, tests/Admin/SubMenuPageTest::aNullKeyInheritsTheMainPageKey | planned |
| Settings screens take a mapped key with no default, filter `option_page_capability_<group>` and gate their page callback | tests/Settings/SettingsPageRegistrarAccessTest::takesAMappedKeyWithNoDefault, ::theOptionsSaveChecksTheProductCapability, ::thePageCallbackIsGated | planned |
| A failed token check is a 403 `csrf_token_mismatch` on every surface | tests/Http/CsrfFailureRendersForbiddenTest::everySurfaceAnswers403CsrfTokenMismatch | planned |
| A cookie REST request needs the `wp_rest` nonce, from `X-WP-Nonce` or `_wpnonce` | tests/Security/RestNonceTest::aCookieRequestNeedsTheWpRestNonce, ::theXWpNonceHeaderIsAccepted, ::theWpnonceParameterIsAccepted | planned |
| A cookie request with no nonce is anonymous and answers 401; an invalid nonce is refused | tests/Security/RestNonceTest::aCookieRequestWithoutANonceIsAnonymous, ::anInvalidNonceIsRefused | planned |
| An application-password request is stateless: no nonce, the capability still applies | tests/Security/RestNonceTest::anApplicationPasswordRequestIsStateless, ::aStatelessRequestStillNeedsTheCapability | planned |
| A request with a login cookie and an `Authorization` header, and a user set early by a plugin, are cookie-based and need the nonce | tests/Security/RestNonceTest::aLoginCookieWithAnAuthorizationHeaderNeedsTheNonce, ::anEarlyUserWithoutAHeaderNeedsTheNonce | planned |
| A client cannot claim statelessness through a header, a query key or a body key; a cross-origin request with `Authorization: Bearer x` and an ambient session is not stateless | tests/Security/RestNonceTest::aClientCannotClaimStatelessness, ::aForgedAuthorizationHeaderDoesNotSkipTheOrigin | planned |
| A cross-origin stateless request is accepted on the capability; a cross-origin cookie request is refused; a cookie caller of an opted-out route is still protected by core | tests/Security/RestNonceTest::aCrossOriginStatelessRequestIsAccepted, ::aCrossOriginCookieRequestIsRefused, ::coreStillChecksTheCookieOnAnOptedOutRoute | planned |
| An anonymous REST POST needs the nonce or the opt-out | tests/Security/RestNonceTest::anAnonymousPostNeedsTheNonceOrTheOptOut | planned |
| The permission callback converts the request, reads the requirements and maps the outcome to `true` or a `WP_Error` with `error` and `status` | tests/Http/WpRestKernelAuthorizeTest::grantedIsTrue, ::loginRequiredIs401Unauthorized, ::capabilityDeniedIs403Forbidden, ::csrfRejectedIs403CsrfTokenMismatch | planned |
| A 401 carries `WWW-Authenticate: Session` | tests/Http/WpRestKernelAuthorizeTest::unauthorizedCarriesTheChallenge | planned |
| The callback never throws, fails closed with `forbidden` and logs at `critical` | tests/Http/WpRestKernelAuthorizeTest::aThrowableDeniesAndIsLogged | planned |
| The callback has no side effect and can run several times for one request | tests/Http/WpRestKernelAuthorizeTest::theCallbackIsSideEffectFreeAndRepeatable | planned |
| `OPTIONS` is not a bypass; the `Allow` header lists only the methods the callback grants | tests/Http/WpRestKernelAuthorizeTest::optionsIsNotABypass, ::theAllowHeaderListsOnlyGrantedMethods | planned |
| The callback and the kernel's listener agree on every kit scenario | tests/Conformance/WpRestPermissionCallbackAgreesWithTheGateTest::everyKitScenarioGivesTheSameOutcome, tests/Http/WpRestKernelHandleTest::aDisagreementIsRefusedByTheListener | planned |
| Both REST registrars read `#[Auth]` and register only through `WpRestKernel::registerRoute()` | tests/Http/Routing/RestRouteRegistrarTest::readsAuthThroughTheGate, tests/Architecture/NoPermissionCallbackOutsideTheKernelTest::onlyRegisterRouteWritesRegisterRestRoute | planned |
| `RestControllerInterface::routes()` and `RestRoute` replace `registerRoutes()`; the base has no permission members | tests/Http/Controller/AbstractWpRestControllerTest::hasNoPermissionMembers, tests/Http/Routing/RestRouteTest::signature | planned |
| `registerRoute()` throws with the route named when login or a capability is declared and its port is missing, and registers nothing | tests/Http/WpRestKernelRegisterRouteTest::failsClosedAndNamesTheRoute, ::loginTrueWithoutAnAuthenticatorNeverAnswers200 | planned |
| `PublicRouteRegistrar::addRoute()` has the router-surface shape; an empty method list is refused; a call after `register()` is refused | tests/Http/Routing/PublicRouteRegistrarTest::signatureFollowsTheRouterSurface, ::anEmptyMethodListIsRefused, ::aRouteAfterRegisterIsRefused | planned |
| The kernel matches the public route, enforces its methods and takes captures into `attributes` | tests/Http/Routing/PublicRouteRegistrarTest::capturesComeFromTheSymfonyMatch, ::aWrongMethodAnswers405 | planned |
| A query variable never selects a route or a capture | tests/Http/Routing/PublicRouteRegistrarTest::aQueryVarCannotForceARoute, ::aQueryVarCannotOverrideACapture | planned |
| `dispatch()` acts only when `$wp->matched_rule` equals the route's regex | tests/Http/Routing/PublicRouteRegistrarTest::dispatchRequiresTheMatchedRuleAndTheExactQueryVarKey | planned |
| The access of a public route is the controller's declaration | tests/Http/Routing/PublicRouteRegistrarTest::undeclaredRequiresLoginAndOptOutIsPublic | planned |
| An admin request is decided by the kernel's gate on the page's and the action's requirements together; a fallback is gated on the page's requirement; the early entry acts only on `admin.php` with a slug of the product | tests/Admin/AdminRouteRegistrarTest::theGateDecidesAnAdminRequest, ::thePageRequirementJoinsTheActionRequirement, ::theFallbackIsGated, ::theEarlyEntryIgnoresAdminPostAndAdminAjax | planned |
| Rewrite rules are flushed when their fingerprint changes and after activation; deactivation removes them; plain permalinks are reported | tests/Http/Routing/PublicRouteRewriteTest::aChangedFingerprintFlushesOnce, ::theFirstInitAfterActivationFlushes, ::aFlushWithoutTheProductIsRepairedOnTheNextInit, ::deactivationRemovesTheRules, tests/Diagnostics/PermalinkStructureCheckTest::reportsPlainPermalinksWithFrontRoutes | planned |
| The registrar has no capability or nonce code of its own | tests/Architecture/NoSecondGateTest::theAdminRegistrarHasNoAccessCode | planned |
| The closed callback table: a user callback calls `WpCallbackGate`; a system callback reads no request input and no current user; a hook not on the table is a user callback | tests/Architecture/HostCallbackTableTest::everyUserCallbackCallsTheGate, ::everySystemCallbackReadsNoRequestInput, ::noSystemCallbackReadsTheCurrentUser, ::aHookNotOnTheTableIsAUserCallback | planned |
| `WpCallbackGate::isGranted()` returns the empty value on refusal; `enforce()` ends with `wp_die()` 401, 403 or 405; a method outside the list is refused before the gate; a forged GET to an `admin_post` handler that accepts POST does nothing; a GET with `nonceOnSafeMethod` needs the nonce | tests/Security/WpCallbackGateTest::isGrantedServesAReturningCallback, ::enforceEndsWithWpDie401403Or405, ::aShortcodeReturnsAnEmptyStringOnRefusal, ::aMethodOutsideTheListIs405, ::aForgedGetToAnAdminPostHandlerDoesNothing, ::aGetActionLinkNeedsItsNonce | planned |
| `admin-post` and `admin-ajax` handlers, shortcodes and filters that return data are gated | tests/Security/WpCallbackGateTest::adminPostAndAjaxHandlersAreGated, ::aFilterReturnsItsInputOnRefusal | planned |
| The session-token read in `destroyLoggedIn()` is the single sanctioned request-bound read of a system callback and feeds no access decision | tests/Architecture/HostCallbackTableTest::theSessionTokenReadIsTheOnlySanctionedRead, tests/Http/Session/WpSessionStorageTest::destroyLoggedInReadsOnlyTheSessionToken | planned |
| Entry points (plugin main file, `uninstall.php`, activation hooks) call one composition function and hold no access code | tests/Architecture/EntryPointsHoldNoAccessCodeTest::theMainFileUninstallAndActivationHoldNoAccessCode | planned |
| `WpRouteAccessReport` merges admin, front and REST routes with prefixed names and lists `default`-source routes | tests/Http/Routing/WpRouteAccessReportTest::mergesTheThreeSurfaces, ::changedListsDefaultSourceRoutes | planned |
| The kit runs against the WordPress kernel and against REST requests | tests/Conformance/WpKernelAccessConformanceTest::theKitRunsAgainstTheKernelContainer, tests/Conformance/WpRestAccessConformanceTest::theKitRunsWithRestRequests | planned |
| Order is login, then capability, then CSRF, with the resolver, middleware and action instrumented | tests/Conformance/WpKernelAccessConformanceTest::theOrderIsLoginCapabilityCsrf, tests/Conformance/WpRestAccessConformanceTest::theOrderIsLoginCapabilityCsrf | planned |
| A capability the host does not know answers 403, never 200 and never 500 | tests/Conformance/UnknownCapabilityDeniesTest::anUnmappedKeyAnswers403 | planned |
| Two products in one request keep separate maps, nonces and gates | tests/Runtime/TwoPluginsOneRequestTest::eachProductDecidesWithItsOwnMapAndNonce (WP-011) | planned |

## Consumer impact

**WordPress products (consumer plugins)**
- The product passes its `WpCapabilityMap` in `WpProductOptions` (`WP-011`), with `CapabilityRegistrar::declared()` as `$own`. Every route that is not public declares a capability; a route that only required login grants a capability of the product to the roles that should reach it. A declaration `#[Auth(capabilities: ['manage_options'])]` that names a core capability fails the boot; the product grants its own capability to the role and maps the key.
- Every route requires login. A product runs `WpRouteAccessReport::rows()` (or `middag:routes:access --changed`) before it adopts the gate, adds `#[Auth]` or `#[Auth(login: false)]` to every route that was open, and commits the JSON that CI diffs.
- A REST controller declares routes through `routes(): list<RestRoute>` or `#[Route]`, and access through `#[Auth]`. It supplies no permission callback. A route that uses `publicPermissionCheck()` declares `#[Auth(login: false)]`.
- A public route is registered with `addRoute($name, $path, $controller, $method, $requirements, $methods)` (`$requirements` may be `[]`, `$methods` may not). A handler closure is not accepted. A public form that anonymous visitors submit declares `#[Csrf(disabled: true)]`.
- An admin POST carries the `csrfToken` prop. A client that posted to admin pages without it gets a 403. A product that read `#[Nonce('action')]` declares `#[Csrf(id: 'action')]`, and the client reads the token for that id from `WpNonceVerifier::getToken()`.
- Every callback action declares a capability, as every route does.
- An `admin-post`, `admin-ajax` or menu callback calls `WpCallbackGate::enforce()` with the methods it accepts (`['POST']` when it changes state), and a GET action link is built with `WpNonceVerifier::actionUrl()` and enforced with `nonceOnSafeMethod`. A shortcode or filter calls `isGranted()`.
- A REST request with an application password needs no nonce, from any origin, and the capability still applies. A product that accepts bearer tokens from a token plugin passes a `bearerTokenCheck` that asks that plugin whether it authenticated the request; a front or admin request is never exempt.
- A product with front routes needs pretty permalinks.

**WordPress boilerplate**
- The boilerplate ships a `WpCapabilityMap` with two keys and the `CapabilityRegistrar` that grants them, a REST controller with `#[Auth]`, a public webhook with `#[Auth(login: false)]` and `#[Csrf(disabled: true)]`, a shortcode that uses `WpCallbackGate`, and a committed `route-access.json` with its CI diff. It extends the three conformance classes of this record.

**Demo's WordPress shell**
- The shared `domain/` controllers declare access with attributes only, and the shell supplies the map, the registrar and the strategies. Its end-to-end suite adds a cookie REST call with and without the `wp_rest` nonce, an application-password call, a forced query variable on a public route, and two plugins in one request that reject each other's nonces.
