---
title: 'WordPress page controller base'
status: accepted
date: 2026-12-04
last-updated: 2026-12-04
lang: en
domains: [wordpress, http]
deciders: [leadership]
decision: 'The page controller base extends the framework controller base, carries no access member, renders an Inertia page by returning a Response, and shares no parent with the REST controller base; every surface derives its namespace, slug and query var from the injected component name.'
related: ["middag-php-framework:FW-002", "middag-php-framework:FW-005", "middag-php-framework:FW-006", "middag-php-framework:FW-014", "middag-php-framework:FW-015", "middag-php-framework:FW-020", "middag-php-framework:FW-022", "middag-php-moodle:MDL-024", WP-002, WP-003, WP-007, WP-008]
enforced_by:
  mdgstan: []
  docs: [docs-middag-dev:docs/framework/reference/adapters/wordpress/controller-bases.md]
---

# WP-001: WordPress page controller base

## Context

A wp-admin page or a front page reaches a controller through the kernel, and the controller answers with a page. The page controller base of the adapter, `AbstractWpController`, has three jobs in the code as it stands, and only one of them belongs to a controller base.

- **It decides access.** The class implements `CapabilityRequirementAwareInterface` (`src/Http/Controller/AbstractWpController.php:48`), and its members `setRequireLogin()` (`:66`), `setRequireCapabilities()` (`:92`), `setRequireCapabilityRequirements()` (`:127`), `beginRouteAuthorization()` (`:143`) and `completeRouteAuthorization()` (`:159`) apply login and capability checks with WordPress functions. `setRequireLogin()` calls `auth_redirect()` (`:69`), which ends the request. The framework has no such member and no such interface: access is one gate in front of the controller (`middag-php-framework:FW-014`, `middag-php-framework:FW-020`), and `WP-008` plugs WordPress into it.
- **It reads the container privately.** `private function container(): ?ContainerInterface` (`:238`) hides the framework base's `container()`, which is `final` and returns the subscribed locator (`middag-php-framework:FW-022`).
- **It renders by emitting.** `render(string $component, array $props = []): void` (`:182`) delegates to `InertiaAdapter::render()`, which echoes the page and ends the request when the request is an Inertia visit (`src/Http/Inertia/InertiaAdapter.php:84-97`). The kernel never sees a `Response` and cannot run `kernel.response` listeners over it, so `Vary: X-Inertia` and the headers that listeners add do not reach the page.

The framework fixes the shape: a controller returns a `Response`, the base follows Symfony's `AbstractController` and reads only subscribed service ids, and access is not a controller concern (`middag-php-framework:FW-022`, `middag-php-framework:FW-014`). Moodle's page base keeps its host concerns (course and enrolment, page layout) and nothing else (`middag-php-moodle:MDL-024`). WordPress has no such concern for a page.

Rejected alternatives:

| Alternative | Why not |
|---|---|
| One controller base for pages and REST, with REST extending the page base | A REST action has no page, no Inertia render and no admin shell, and its request is handed to it by WordPress. A shared parent carries page members into REST. |
| Keep the access members on the page base and have the gate call them | A second place that decides access. The members run after argument resolution, and a controller that does not extend the base would run with no check at all. |
| Keep `render()` emitting and ending the request | The kernel cannot return, filter or test a response that has already been echoed, and the redirect after a POST cannot carry its `Location` (`WP-007`). |
| Three routing surfaces with literal slugs | Several plugins share one request and would collide on a menu slug, a query variable or a route namespace. |

## Decision

1. **`Middag\WordPress\Http\Controller\AbstractWpController` extends `Middag\Framework\Http\Controller\AbstractController`**, `@api`, and implements no role of its own. It inherits the container role and the request role (`middag-php-framework:FW-014`) and the final `container()` of the framework base. It declares no `private` `container()`.
2. **It carries no access member.** `setRequireLogin()`, `setRequireCapabilities()`, `setRequireCapabilityRequirements()`, `beginRouteAuthorization()`, `completeRouteAuthorization()`, `CapabilityRequirementAwareInterface` and every check they ran are not part of the class. A page controller declares access with `#[Auth]`, and the gate decides before the controller is called (`WP-008`).
3. **`render()` returns the page as a `Response`.**

   ```php
   protected function render(string $component, array $props = []): Response;
   public static function getSubscribedServices(): array;
   ```

   `getSubscribedServices()` returns `[...parent::getSubscribedServices(), '?' . InertiaAdapter::class]`, so the adapter arrives in the subscribed locator and nowhere else is read. `render()` reads it with `container()->get(InertiaAdapter::class)` and throws a `LogicException` that names the class when the locator holds no adapter. It returns `InertiaAdapter::render()`'s `Response`.
4. **`InertiaAdapter` builds responses and does not emit.** `InertiaAdapter::render(string $component, array $props = []): Response` returns the page, and `InertiaAdapter::location(string $url): Response` returns the `409` with `X-Inertia-Location` for an Inertia request and a `RedirectResponse` otherwise. Neither calls an emitter, `exit` or `wp_redirect()`. The kernel emits through `WpResponseEmitter` (`WP-007`).
5. **A page controller shares no parent with a REST controller.** `AbstractWpRestController` implements the container role only (`middag-php-framework:FW-014`), has no page, no render and no admin-shell member, and receives its request through the argument resolver (`WP-007`). Both bases are controllers of the same shared kernel and the same gate; they differ in what they offer to write a response.
6. **Every surface derives its namespace from the injected component name, never from a literal.** The REST namespace is `<componentName>/<version>`, the menu slug and the page slugs derive from `componentName()`, and the public query variable is `<slug>_route`. The component is the `HostComponentContextInterface` the consumer injects (`middag-php-framework:FW-015`); the `HostContext` slot is never read. Two plugins in one request therefore expose disjoint REST roots, menus and query variables.

## Symfony reference

Versions checked: `symfony/http-kernel` 7.4 v7.4.25 and 8.1 v8.1.13; `symfony/service-contracts` v3.8.1 on both lines. Every line below was opened in the package.

| Behaviour | Symfony 7.4 | Symfony 8.1 |
|---|---|---|
| A controller returns a `Response`; a value that is not one goes to `kernel.view`, and the kernel throws when no listener makes a `Response` | `http-kernel HttpKernel.php:195`, `:200`, `:205` | `HttpKernel.php:200`, `:205`, `:210` |
| A controller class is instantiated by the controller resolver, with a check on its container | `http-kernel Controller/ControllerResolver.php:54`, `:150` | same |
| A service subscriber lists the ids it reads | `service-contracts ServiceSubscriberInterface.php:31`, `:61` | same |
| Controllers tagged `controller.service_arguments` get an argument locator | `http-kernel DependencyInjection/RegisterControllerArgumentLocatorsPass.php:37`, `:54` | same |
| An argument typed with a service is resolved from that locator | `http-kernel Controller/ArgumentResolver/ServiceValueResolver.php:26`, `:33` | same |

WordPress 6.9.4 host references (paths under the WordPress root):

| Behaviour | Reference |
|---|---|
| `auth_redirect()` redirects and ends the request | `wp-includes/pluggable.php:1276` |
| Several plugins load in one request, after `plugins_loaded` | `wp-settings.php:593` |

## Deliberate exceptions

| Exception | Reason |
|---|---|
| The page base has no `handle()` and no `preHandle()`. | Those are Moodle's page and course setup (`middag-php-framework:FW-014`). A WordPress page has no equivalent, and the framework's per-request hook `initializeRequest()` is enough. |
| `AbstractWpRestController` and `AbstractWpController` do not share a parent although both extend the framework base's container role. | A shared parent carries page members into REST and REST registration members into pages. They share the gate, the kernel and the attributes, which is what a family needs. |

## Tests that prove it

Test classes live under `tests/` of `middag-io/wordpress`.

| Clause | Test | State |
|---|---|---|
| `AbstractWpController` extends the framework base and implements no role of its own | tests/Http/Controller/AbstractWpControllerTest::extendsTheFrameworkControllerBase | coded |
| The page base has no access member and does not implement `CapabilityRequirementAwareInterface` | tests/Http/Controller/AbstractWpControllerTest::hasNoAccessMember, tests/Architecture/NoSecondGateTest::theControllerBasesHaveNoAccessCode | coded |
| The page base declares no `private` `container()` and inherits the final one | tests/Http/Controller/AbstractWpControllerTest::inheritsTheFinalContainerAccessor | coded |
| `render()` returns a `Response` and reads the adapter from the subscribed locator | tests/Http/Controller/AbstractWpControllerTest::renderReturnsAResponse, ::getSubscribedServicesAddsTheInertiaAdapter | coded |
| `render()` throws a `LogicException` that names the adapter when the locator holds none | tests/Http/Controller/AbstractWpControllerTest::renderThrowsWhenNoInertiaAdapterIsSubscribed | coded |
| `InertiaAdapter::render()` and `location()` return a `Response` and never emit, exit or redirect | tests/Http/Inertia/InertiaAdapterRenderTest::renderReturnsAResponseAndEmitsNothing, tests/Http/Inertia/InertiaAdapterRenderTest::locationReturnsA409ForAnInertiaRequestAndARedirectOtherwise | coded |
| A page response passes the `kernel.response` listeners (`Vary: X-Inertia`) | tests/Http/Routing/PageResponseListenersTest::aPageResponseCarriesVaryXInertia | coded |
| The REST base implements the container role only and shares no parent with the page base | tests/Http/Controller/AbstractWpRestControllerTest::implementsTheContainerRoleOnly, tests/Http/Controller/ControllerBasesTest::theTwoBasesShareNoParentBeyondTheFrameworkRoles; the container reaches a REST controller built by the kernel, tests/Integration/Http/RestEntryIntegrationTest::aRestControllerOnTheBaseHasItsContainer | coded |
| Every surface is namespaced by the component name, with no brand literal | tests/Architecture/RoutingBrandLiteralTest::routingSourceFileHasNoBrandStringLiteral | coded |
| Two plugins in one request expose disjoint REST roots, menu slugs and query variables | tests/Runtime/TwoPluginsOneRequestTest::restNamespacesAreDisjoint, ::menuSlugsAndQueryVarsAreDisjoint (WP-011) | coded |
| Reference page of the controller bases and why they do not share a parent | doc `docs-middag-dev:docs/framework/reference/adapters/wordpress/controller-bases.md` | coded |

## Consumer impact

**WordPress plugins (consumer plugins)**

- `AbstractWpRestController` implements the framework's `ContainerAwareInterface` (FW-014). `WpBootstrap::configure()` autoconfigures every subclass with a `setContainer()` call that passes the plugin's container when the controller is built, and the base reads it through a final protected `container()`. A REST controller of a plugin that declares its own `setContainer()` or `container()` must rename it.- A page controller extends `AbstractWpController` and declares `#[Route]` and `#[Auth]`. It calls no login or capability member, and it returns `$this->render('Orders/Index', $props)`. A plugin that called `setRequireLogin()` or `setRequireCapabilities()` in a constructor or in an action declares the same requirement with `#[Auth]`.
- A plugin that overrides `container()` removes the override and reads `$this->container()`.
- A controller that needs another service lists it in `getSubscribedServices()` with `array_merge(parent::getSubscribedServices(), [...])`, or takes it as an action argument.

**WordPress boilerplate**
- The boilerplate's page controller extends `AbstractWpController`, declares `#[Auth]` and returns `render()`. It has no access call. One test drives it through the kernel and asserts the `Vary: X-Inertia` header.

**Demo's WordPress shell**
- The shell's page controllers are the shared `domain/` controllers on the framework base. Where the WordPress page needs the adapter, the shell uses `AbstractWpController` and nothing else from this package.
