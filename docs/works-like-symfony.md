# Works like Symfony

`middag-io/framework` is Symfony underneath, and this package is the adapter that runs it inside WordPress. The framework's own page states the rule and lists every deliberate difference it makes against Symfony: [Works like Symfony](https://github.com/middag-io/middag-php-framework/blob/main/docs/works-like-symfony.md).

This page is the WordPress half: **what changes because WordPress, not Symfony, owns the request**. Nothing here is a second API. The adapter implements the framework's ports with native WordPress APIs; where a Symfony name survives, it means the Symfony behaviour, and where WordPress decides instead, it is written below with the reason.

## The rule

1. **A Symfony name still means Symfony behaviour.** `#[Route]` and its arguments, `#[MapRequestPayload]`, the validator and its constraints, `UrlGeneratorInterface`, `RouteNotFoundException`, `MissingMandatoryParametersException`: when the adapter exposes one, it behaves as Symfony's does.
2. **WordPress owns its surfaces.** On the three surfaces (REST, admin and the public rewrite), WordPress matches the request, decides the user and emits before the framework can. The differences below are all consequences of that one fact, not preferences.
3. **A difference that is not written down is a bug.** This page, and [`API-STABILITY.md`](../API-STABILITY.md) behind it, are the contract; each guarantee there names the test that proves it.
4. **The adapter adds no composition root.** A plugin wires it. Nothing here reads `$_SERVER`, `$_GET` or a host global in your place outside the request factory.

## Routing

`#[Route]` is Symfony's attribute, read by Symfony's `AttributeClassLoader` through the framework's `RouteLoader`, and every argument the framework supports applies. The router implements Symfony's `UrlGeneratorInterface`, and `generate()` and `generateUrl()` return the same string, with Symfony's exceptions for an unknown route name or a missing parameter.

Differences, all of them WordPress's doing:

- **WordPress matches REST, not Symfony.** A request with a method the route does not declare gets `404` with code `rest_no_route`, where Symfony's matcher answers `405` with `Allow`.
- **A route name does not generate a REST URL.** Use `rest_url()` for a REST endpoint; `generate()` covers admin routes.
- **Admin trims a trailing slash** on the request path before matching.
- **Class-level `#[Route]` contributes its path prefix and its name prefix only**; declare methods and requirements on each method-level attribute.
- **`locale:` is refused** at registration on a REST route: WordPress cannot honour it, so failing at registration says so instead of dropping it in silence.
- **A route default does reach the action**, which took work: WordPress passes the URL captures and nothing else, so the adapter carries the `#[Route]` defaults with the route and writes them as request attributes under the captures — a capture of the same name wins, as in Symfony. Symfony's own `_` keys are left out.
- **`#[Route(env: ...)]` is honoured**, with the host's environment mapped by the framework's `RouteEnvironment`.

## Access

The framework's `#[Auth]` is the authorization, checked before any argument is resolved. There is no `security.yaml`, no firewall and no voter — on WordPress there could not be: the host owns the user.

Differences:

- **Login is required by default on every surface.** A route with no `#[Auth]` requires login. Only `#[Auth(login: false)]` **in the concrete controller body** makes a route public: an inherited or trait opt-out is ignored, because a public route must be a decision someone wrote in that class.
- **A REST route that requires login and declares no capability is refused at registration.** On WordPress any visitor can become a logged-in user, so "logged in" alone is not an authorization.
- **The capability is a key of the plugin's capability map**, not a WordPress capability string in the attribute, so the mapping stays in one place and an unmapped key answers 403 rather than opening the route.

## CSRF and nonces

CSRF is on by default for an authenticated composition, per route, with `#[Csrf(disabled: true)]` as the opt-out, as in the framework.

Differences:

- **The REST surface uses WordPress's nonce.** A cookie-authenticated REST request needs `X-WP-Nonce` (or `_wpnonce`), which is WordPress's own rule, and a stateless credential (an application password, a bearer token the plugin verifies) is exempt — a client cannot claim statelessness to skip it.
- **The origin is checked before the token**, and a cross-origin cookie request is refused even with a valid nonce.

## Request and response

The request the framework handles is a Symfony `Request`, built once per WordPress request by the adapter's factory, and the response is a Symfony `Response`.

Differences:

- **The adapter builds the request; the kernel never reads the globals.** On REST the Symfony request is built from the `WP_REST_Request`, and it is converted once, so the permission callback, the `Allow` check and the route callback all decide on the same object.
- **The response's status wins over WordPress's.** WordPress may already have sent a status (`status_header()` in `WP::handle_404()` runs before `template_redirect`); the emitter replaces it.
- **One value per header, cookies appended**, because that is what WordPress's own output stack can carry.

## Errors

Status, logging and the error envelope are the framework's, which is to say Symfony's `ErrorListener` for status and log and the framework's renderer for the body.

Differences:

- **A REST error is also a `WP_Error` shape where WordPress expects one**, carrying the same `code` as the envelope, so a WordPress client and a JSON client read the same failure.
- **A failure on an admin page renders as an admin notice**, inside the admin chrome, not as a bare Symfony error page.

## The container

The container is Symfony's, compiled and frozen, as in the framework.

Differences:

- **It is dumped per plugin and per site**, and a dumped container is what a request loads: WordPress has no warm-up step, so the dump is the cache. The key covers the component, the asset version, the environment, debug and the base path.
- **Two plugins in one request keep two containers.** Each plugin has its own kernel, its own facade slot and its own session namespace; nothing is shared through a static.
- **`src/` declares no static mutable state at all**, which a guard test enforces, because process-wide state collides between two plugins in one request.

## Messenger

The bus is Symfony Messenger, as in the framework, with the same attributes and the same console commands where a console exists.

Differences:

- **The worker is WordPress's.** Action Scheduler runs the queue, and the adapter implements the framework's receiver over it; there is no long-running Symfony worker on a shared host.
- **Recurring commands are projected onto Action Scheduler**, declared the framework's way, and a WP-Cron event reconciles the projection, so a declaration that changed is rescheduled without a deploy step.

## Inertia and the client library

The Inertia server side is the framework's, protocol to the letter.

Differences:

- **The mount element carries the root contract of the client library**: the stable class its CSS is scoped to, the per-plugin `data-middag-scope`, and a per-component id. Two plugins on one page therefore keep their own CSS, theme tokens and portal container.
- **The asset version is the component's**, so a client holding a page from before a plugin update gets the 409 and reloads.

## What WordPress takes over

| Symfony would | Here WordPress does |
|---|---|
| match every route | match REST and the rewrite surface; the framework matches what WordPress hands it |
| decide the user from a firewall | decide the user (`determine_current_user`), which the adapter reads |
| run a worker process | run Action Scheduler and WP-Cron |
| own the session | own the session; the adapter stores its own data in user meta or a transient |
| send the response | send it through WordPress's output stack, with the emitter overriding the status |
| cache the container on warm-up | load a dumped container per plugin and per site |

## Where to check a claim

Every guarantee in [`API-STABILITY.md`](../API-STABILITY.md) names the test that proves it, and a test under `tests/Integration/` runs on a real WordPress and a real database. The decision behind an area is its `WP-NNN` record in [`decisions/`](decisions/).
