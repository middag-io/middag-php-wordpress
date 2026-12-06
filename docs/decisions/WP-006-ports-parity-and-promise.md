---
title: 'Ports parity and the promise of each port'
status: accepted
date: 2026-12-04
last-updated: 2026-12-06
lang: en
domains: [wordpress, adapters, ports, stability]
deciders: [leadership]
decision: 'Every framework port has a WordPress end or a stated refusal, listed once in a closed table by class A to E with its mark and the conformance test that proves it; marks follow the framework, no type is experimental to avoid an implementation, and every end is built per plugin.'
related: [middag-php-framework:FW-001, middag-php-framework:FW-008, middag-php-framework:FW-010, middag-php-framework:FW-015, middag-php-framework:FW-016, middag-php-framework:FW-017, middag-php-framework:FW-020, middag-php-framework:FW-021, middag-php-framework:FW-022, middag-php-framework:FW-023, middag-php-framework:FW-024, middag-php-moodle:MDL-023, middag-php-moodle:MDL-024, middag-php-moodle:MDL-025, middag-php-moodle:MDL-026, middag-php-moodle:MDL-027, middag-php-moodle:MDL-028, WP-003, WP-007, WP-008, WP-009, WP-010, WP-011, WP-012, WP-013]
enforced_by:
  mdgstan: []
  docs: []
---

# WP-006: Ports parity and the promise of each port

## Context

FW-015 says a host enters the framework only through adapters that implement its ports. FW-024 sorts the ports into five classes (A to E), gives each class a promise, and ships a conformance kit that an adapter runs in its own test suite. This package has no list of what it implements, no kit run and no statement of what each class it exports promises. Facts about the code:

- **Six ports are bound.** `Runtime/WpBootstrap.php:55-58` and `:64-73` bind the config resolver, the user context, the translator, the maintenance gate, the connection with its dialect, and the hookfile loader, plus one synthetic `wordpress.wpdb` (`:52`). The class is an instance `BootstrapInterface` (`:47`, `:49`) and receives no component context.
- **Most ports have no WordPress class.** `src/` holds no authenticator, capability checker, CSRF verifier, host session storage, mail transport, destination guard, cache adapter, transaction manager, component name resolver, facade loader, schema builder adapter, Messenger transport, failure transport, actor or origin resolver, PSR-3 logger or exception renderer. The only logging helper is the static, `@internal` `Support/LogSupport.php:41`.
- **Own contracts stand where a framework port or a Symfony contract should.** `Http/Contract/RequestAuthenticatorInterface.php:43` and `:52` take a `WP_REST_Request`. `Http/Contract/ResponseEmitterInterface.php:28-58` has `status()`, `header()`, `write()` and `terminate()`. `Mail/WpMailer.php:37` implements the framework's own `MailerInterface`. `Http/Client/HttpClient.php:34` sits on `wp_remote_request()` and reaches mTLS through an `http_api_curl` action (`:22-27`), and it is not a Symfony `HttpClientInterface`. `Translation/WpTranslator.php:31` implements the framework's own `get()` and `has()` (`:37`, `:47`), not the Symfony `TranslatorInterface`.
- **The cache never persists without a drop-in.** `Support/CacheSupportPsr16.php:57-66` calls `wp_cache_get()` and nothing else. Without a persistent object cache, WordPress keeps that data for the request only. The group prefix defaults to `middaglib_` (`:50`), a name that two plugins would share.
- **No schema path.** `Database/WpdbConnectionAdapter.php:79-80` says WordPress owns its schema through `dbDelta()` and returns `false` for `SchemaDiff`. Nothing applies the `#[Table]` descriptors.
- **The kernel is one static contract.** `Runtime/Kernel.php:68` implements `KernelInterface`, whose four entry points are static (`:88`, `:100`, `:158`, `:174`), and each consumer subclass holds the instance in a static property of its own (`:231-235`).
- **`API-STABILITY.md` has two levels and no ports section.** It names the composition-root concretes as public because the consumer must name them (section "Stability levels"), and names `Runtime\Kernel` as an extension point (section "Extending"). No test runs a conformance class: `tests/` has unit tests of each class and no `Conformance` directory.

WordPress shapes the problem in three ways. Several plugins share one process and one copy of this library, so a port end that keeps a name, a key or a map in a static or in a shared default serves every plugin at once. WordPress has no PHP session: its session tokens are user meta (`wp-includes/class-wp-user-meta-session-tokens.php:17`). A REST route is guarded by a `permission_callback` that WordPress calls after its own cookie check (`wp-includes/rest-api/class-wp-rest-server.php:1258-1259`), and a nonce is bound to the user and the session token (`wp-includes/pluggable.php:2531-2542`).

## Decision

### The table is the list

1. **One closed table.** The table "Ports and their WordPress ends" below is the whole list. It has one row for every contract that FW-024 puts in a class and for every Symfony contract that FW-024 names. A row names the framework port, the WordPress end, the mark, the test that proves it and the record that owns the behaviour. A port with neither a WordPress class, nor a framework default left bound on purpose, nor a stated refusal is a defect of this package. `PortMatrixTest` reads the framework's `Contract` interfaces and fails on a port that is missing from the table.
2. **Marks follow the framework.** Class A and class C ends carry the full promise. Class B ends with two implementations carry the full promise with the label "host port". Class D ends carry the label "host-specific". Class E ends and class B ends with one implementation carry the framework's `@experimental` mark. The package adds no mark of its own. No type is `@experimental` because an implementation is missing: a port without a WordPress end does not exist (rule 1).
3. **A type that implements an `@experimental` framework port is `@experimental`.** An adapter cannot promise a shape that the framework does not. The closed list of experimental types of this package is `Database\WpTransactionManager`, `Runtime\WpComponentNameResolver`, `Runtime\WpFacadeLoader` and `Runtime\WpKernel`. The exit rule is FW-024's: a type leaves the list, and becomes `@api`, in the MINOR that carries the framework's promotion of its port. Entering the list is announced in the `CHANGELOG`. `ExperimentalListTest` fails when the list and the tags in `src/` differ.
4. **Every end runs the kit.** For each kit piece of FW-024 the package has one `final` subclass under `tests/`, at the path and with the name the owner record fixes. `KitCoverageTest` and `NoSkippedClauseTest` find every subclass by the kit class it extends, wherever it lives, never by its directory or its name. A subclass supplies the factories and the capability methods of the kit class and nothing else. It never overrides a clause, never skips one and never marks one incomplete. A release is cut only when the subclasses pass. One clause is the known exception: WordPress has only integer user ids (`id(): ?int`, `WP-008` rule 7), so the access kits skip the string and UUID ids of `theIdKeepsItsTypeForAnIntegerAndForAUuid`. The framework kit lets a host declare the id type it supports (integer, string or both) from `middag-io/framework` 2.0.0-rc.14; the skip goes away when the floor moves there. The answers a capability method gives are fixed in "Kit answers" below, so a reviewer reads them in one place.
5. **A port without a kit piece is proved by a named test of the package.** FW-024 has no kit piece for `HostEventBridgeInterface`, `ConditionCompilerInterface`, `SchemaBuilderAdapterInterface`, `TransactionManagerInterface`, `ComponentNameResolverInterface`, `FacadeLoaderInterface`, `ExceptionRendererInterface`, the actor, origin and PSR-3 logger ports, and the projection of `RecurringCommandCatalog`. Each of those rows names its own test, and `PortsWithoutAKitPieceTest::everyPortWithoutAKitPieceNamesAPackageTest` fails when a row of these ports has no test or names one that does not exist. When the framework adds a kit piece for one of them, the package adds the subclass in its next MINOR and the row changes its test.
6. **Every end is built per plugin.** An end that holds the identity of a plugin (the cache group, the nonce action prefix, the session key, the text domain, the capability map, the facade slot, the route collection) receives it by constructor from that plugin's `HostComponentContextInterface` or from a value the plugin's composition passes. No class in the table reads the process-wide `HostContext` slot, holds a static property (the base kernel's closed list of WP-011, keyed by product class, is the one exception) or keeps a default that two plugins would share. Two plugins in one request, each with its own container, resolve their own context, nonces, session keys, cache group, text domain, capability map, routes, facade slot and Model slot, and neither reads the other's. `TwoPluginsOneRequestTest` (WP-011) proves it. The product kernel that carries the per-plugin state is WP-011's. This record fixes the port side.
7. **One binding point.** `Middag\WordPress\Runtime\WpBootstrap` is the only place where the package binds ports. It implements the framework's `BootstrapInterface` (class A, FW-024), has no static member and is `@api`. WP-011 owns its declaration, `__construct(HostComponentContextInterface $component, WpProductOptions $options)`, the table of what `configure()` binds, the list of ids it tags `middag.host_entry`, the runtime factory of `\wpdb` and the rule that the dump holds no site value. This record does not repeat them.
8. **`WpBootstrap` runs the bootstrap kit.** `WpBootstrapConformanceTest` extends the framework's `BootstrapConformanceTestCase` (FW-024): `platform()` is `'wordpress'`, `getProjectRoot()` is an existing directory, and `configure()` on a fresh `ContainerBuilder` compiles with `KernelPasses::register()`, because every port is bound and the capability map of the default `WpProductOptions` is the empty map that denies every key (WP-011).
9. **No parallel contract.** No WordPress interface duplicates a framework port or a Symfony contract. `Http\Contract\RequestAuthenticatorInterface`, `Http\Contract\ResponseEmitterInterface`, `Mail\WpMailer`, `Http\Client\HttpClient` with `HttpResponse`, `Support\CacheSupportPsr16`, `Http\Auth\WpSessionAuthenticator`, `Security\Attribute\Nonce` with `CsrfGuard`, and the own `get()` and `has()` contract of `WpTranslator` leave the public surface in the record named in the table, with no alias. The interfaces that stay are class D concepts with no framework port: `Http\Contract\RouterInterface`, `Privacy\Contract\PersonalDataProviderInterface`, `Security\Enum\CapabilityEnumInterface` and `Diagnostics\Contract\DiagnosticCheckInterface`.
10. **Class C defaults stay bound.** For a class C port where WordPress already solves the matter, the package binds nothing, the framework default stays, and the table says what WordPress offers instead. `WpBootstrapTest::leavesClassCDefaultsToFrameworkDefaults` asserts that `configure()` defines none of the four ids and that the hasher and error reporter defaults are bound once `FrameworkDefaults::register()` has run. From rc.12 the framework binds the hasher (`NativePasswordHasher`) and the error reporter (`NullErrorReporter`) in the builder when nothing else is bound; the signature verifier and the profile collector are classes (`HmacSignatureVerifier`, `ProfileCollector`) that a host binds when it wants them, so for those two "the default stays" means that the package binds nothing. The framework's rc.12 null default of `UserContextResolverInterface` (`NullUserContextResolver`) is a fallback for class A row 9 only when no host binding exists: `configure()` binds `WpUserContext` first, so the null resolver is never registered in a product container (`WpBootstrapTest::theWordPressUserContextWinsOverTheFrameworkNullDefault`, `HostBindingsCompositionTest::theUserContextIsTheWordPressOneNotTheNullDefault`).
11. **The promise is written in `API-STABILITY.md`.** The section "Ports and promise" below is the text that goes into that file. The table is copied into it as the section "Ports", and `PortMatrixTest` keeps the copy and this record equal.

### Ports and their WordPress ends

WordPress classes are under `Middag\WordPress\` and are `@api` unless the mark says otherwise. A concrete that only `WpBootstrap::configure()` names is `@internal`, and the promise of its port is the framework interface's. The current `@api` concretes stay `@api`. The proof column names the kit subclass by its class under `tests/`, at the path the owner record fixes; the clauses are those of the kit piece in FW-024.

**Class A: common ports, full promise**

| # | Framework port | WordPress end | Mark | Proof | Owner |
|---|---|---|---|---|---|
| 1 | `BootstrapInterface` | `Runtime\WpBootstrap` (instance `configure()`) | full | `WpBootstrapConformanceTest` (rule 8) | WP-011 |
| 2 | `HostComponentContextInterface` | `Runtime\WpComponentContext` | full | `WpComponentContextConformanceTest` | WP-006 |
| 3 | `ConfigResolverInterface` | `Config\WpConfigResolver` | full | `WpConfigResolverConformanceTest` (`seed()` writes the option the resolver reads) | WP-006 |
| 4 | `MaintenanceGateInterface` | `Runtime\WpMaintenanceGate` (`@internal`) | full (port) | `WpMaintenanceGateConformanceTest` (`enterMaintenance()` writes the drop-in file, `leaveMaintenance()` deletes it) | WP-006 |
| 5 | `HookfileLoaderInterface` | `Runtime\Loader\WpHookfileLoader` | full | `WpHookfileLoaderConformanceTest` (the factory points the loader's path filter at `$directory`) | WP-006 |
| 6 | `ConnectionAdapterInterface` with `SqlDialectInterface` | `Database\WpdbConnectionAdapter` with `Database\WpdbSqlDialect` | full | `WpConnectionDialectConformanceTest` | WP-012 |
| 7 | `VersionTrackerInterface` | `Persistence\VersionTracker` | full | `WpVersionTrackerConformanceTest` | WP-012 |
| 8 | `FilesystemInterface` | `Filesystem\WpPrivateFilesystem`, the protected store: `<uploads basedir>/middaglib-private/<plugin slug>-<segment>` (a random segment the site draws once) or `WpProductOptions::$privateDirectory`, with the controls b and d of the container dump (WP-011); no encryption and no MAC | full | `WpFilesystemConformanceTest` and `WpPrivateFilesystemTest` | WP-006 |
| 9 | `UserContextResolverInterface` | `Bus\WpUserContext` | full | `WpUserContextConformanceTest` (`actAsUser()` calls `wp_set_current_user()`) | WP-006 |
| 10 | `AuthenticatorInterface` with `CapabilityCheckerInterface` | `Http\Auth\WpAuthenticator` with `Security\WpCapabilityChecker` and `Security\WpCapabilityMap` | full | `WpKernelAccessConformanceTest` and `WpRestAccessConformanceTest` on the stubs, `WpKernelAccessOnWordPressTest` and `WpRestAccessOnWordPressTest` on a real WordPress (all extend `AccessConformanceTestCase`), and `WpRestPermissionCallbackAgreesWithTheGateTest` | WP-008 |
| 11 | `CsrfTokenVerifierInterface` | `Security\WpNonceVerifier` | full | `WpNonceVerifierConformanceTest` | WP-004 |
| 12 | `ResponseEmitterInterface` | `Http\WpResponseEmitter` | full | `WpResponseEmitterConformanceTest` | WP-007 |
| 13 | Symfony mail `TransportInterface` | `Mail\WpMailTransport` | full | `WpMailTransportConformanceTest` | WP-012 |
| 14 | Symfony `TranslatorInterface` with `TranslationProbeInterface` | `Translation\WpTranslator` | full | `WpTranslatorConformanceTest` | WP-012 |
| 15 | Symfony cache `AdapterInterface` | `Cache\WpObjectCacheAdapter` | full | `WpObjectCacheAdapterConformanceTest` and `WpTransientCacheAdapterConformanceTest` (one per backend) | WP-012 |
| 16 | Symfony `HttpClientInterface` as a guarded decorator | the framework's `GuardedHttpClient` with `Http\Client\WpDestinationGuard` (`@internal`) | full | `WpHttpClientDecoratorConformanceTest` | WP-012 |

**Class B: host ports**

| # | Framework port | WordPress end | Mark | Proof | Owner |
|---|---|---|---|---|---|
| 17 | `HostEventBridgeInterface` | `Bus\WpHostEventBridge` | host port | `WpHostEventBridgeTest::dispatchBroadcastsANativePrefixedAction` | WP-011 |
| 18 | `ConditionCompilerInterface` | `Persistence\Query\WpdbConditionCompiler` | host port | `WpdbConditionCompilerTest::equalityEmitsANamedPlaceholder` | WP-012 |
| 19 | `SchemaBuilderAdapterInterface` | `Database\Schema\WpDbDeltaSchemaBuilderAdapter` | host port | `WpDbDeltaSchemaBuilderAdapterTest::appliesAdditivelyAndRefusesAlteration` | WP-012 |
| 20 | `HostSessionStorage` | `Http\Session\WpSessionStorage` | host port | `WpSessionStorageConformanceTest` | WP-013 |
| 21 | `TransactionManagerInterface` | `Database\WpTransactionManager` | `@experimental` | `WpTransactionManagerTest::executeAtomicRollsBackAndRethrows` | WP-012 |
| 22 | `ComponentNameResolverInterface` | `Runtime\WpComponentNameResolver` | `@experimental` | `WpComponentNameResolverTest::returnsThePluginSlug` | WP-006 |
| 23 | `FacadeLoaderInterface` | `Runtime\WpFacadeLoader` | `@experimental` | `FacadeSlotBootTest::aProductOnTheDefaultFacadeSlotIsRefusedAtBoot` | WP-011 |

**Class C: services the standalone provides**

| # | Framework port | WordPress end | Mark | Proof | Owner |
|---|---|---|---|---|---|
| 24 | `PasswordHasherInterface` | none bound; the default stays. WordPress offers `wp_hash_password()` (`pluggable.php:2747`) for its own users, and the adapter never hashes a WordPress user's password | full | `WpBootstrapTest::leavesClassCDefaultsToFrameworkDefaults` | WP-006 |
| 25 | `SignatureVerifierInterface` | none bound; the default stays. `wp_hash()` (`pluggable.php:2713`) is a site-keyed hash, not a verifier of a third party's signature | full | same test | WP-006 |
| 26 | `ErrorReporterInterface` | none bound; the framework default `NullErrorReporter` stays. WordPress offers the PHP error log through `WP_DEBUG_LOG` (`load.php:578`) | full | same test | WP-009 |
| 27 | `ProfileCollectorInterface` | none bound; the default stays | full | same test | WP-006 |
| 28 | `SecretRedactorInterface` | the framework's `DefaultSecretRedactor`, bound by `configure()` with the WordPress fragments (`nonce`, `cookie`, `session`, `wordpress_logged_in`, `wordpress_sec`, `salt`); no WordPress class | full | `WpSecretRedactionTest::wordpressKeysAreRedacted` | WP-009 |
| 29 | `ActorResolverInterface` | `Logging\WpActorResolver` | full | `WpActorResolverTest::valuesByEntry` | WP-009 |
| 30 | `OriginResolverInterface` | `Logging\WpOriginResolver` | full | `WpOriginResolverTest::valuesByEntry` | WP-009 |
| 31 | PSR-3 `LoggerInterface` | `Logging\WpErrorLogLogger` as the inner logger of `FailSafeLogger(RedactingLogger(inner))` | full | `WpErrorLogLoggerTest::createsNoFileAndRaisesNoError` | WP-009 |
| 32 | `ExceptionRendererInterface` | `Http\WpExceptionRenderer` | full | `WpExceptionRendererTest::isBoundAsTheFrameworkRenderer` | WP-009 |
| 33 | Messenger host transport (`SenderInterface`, `ReceiverInterface`, `TransportInterface`, `ListableReceiverInterface`) | `Bus\WpActionSchedulerTransport` (send side over Action Scheduler with the WP-Cron fallback; its receive side is inert), `Bus\WpActionReceiver` (`@internal`, one delivery) and `Bus\WpFailureTransport`, built from the DSN by `Bus\WpActionSchedulerTransportFactory` and `Bus\WpFailureTransportFactory` | full | `WpHostReceiverConformanceTest` and `WpHostTaskFailureSemanticsTest` | WP-010 |
| 34 | `RecurringCommandCatalog` (read API) | `Bus\WpRecurringProjection::plan()` with `Bus\WpRecurringScheduler` and `Bus\WpMessengerHooks` | full | `WpRecurringProjectionTest::refusesSixFieldsHashedAndUnknownMacros` | WP-010 |

Row 32 is a class C port that FW-024 leaves out of its table: the framework binds `DefaultExceptionRenderer` and a host overrides it (FW-010). This record classifies it. `PortMatrixTest` carries the row until the framework table has it.

**Class D: concepts both adapters have and the framework has no port for**

| # | Concept | WordPress end | Mark | Proof | Owner |
|---|---|---|---|---|---|
| 35 | Router | `Http\Routing\WpRouter` with `Http\Contract\RouterInterface` | host-specific | `WpRouterSignatureConformanceTest` (`createRouter(): UrlGeneratorInterface`) and `WpRouterTest::implementsTheAdapterContract` (coded) | WP-007 |
| 36 | The host's own authentication objects behind the authenticator port | `WP_User` and the WordPress session, read only inside `WpAuthenticator`; `RequestAuthenticatorInterface` leaves | host-specific | `WpAuthenticatorTest::implementsTheFrameworkInterface` and `NoParallelAuthenticationTest::noRequestAuthenticatorNoWpHttpKernelNoNonceAttributeNoCsrfGuard` | WP-008 |
| 37 | Capability registries and definitions | `Security\CapabilityRegistrar`, `Security\Enum\WpCapability`, `Security\Enum\WooCommerceCapability`, `Security\Enum\CapabilityEnumInterface` | host-specific | `CapabilityRegistrarTest::registerGrantsEveryDeclaredCapabilityPerRole` (coded) | WP-008 |
| 38 | Plugin schema upgrade | `Database\WpTableNames`, `Database\Schema\WpMigrationRunner`, `Database\Schema\WpSchemaUpgrader` and the package-owned test case `Database\Schema\Conformance\PluginSchemaConformanceTestCase` (it is not a piece of the FW-024 kit) | host-specific | `WpSchemaUpgraderTest::runsOnceUnderALockAndKeepsVersionOnFailure`, `WpMigrationRunnerTest::installsAndUpgradesThroughTheAdapter`, `WpTableNamesTest::buildsPhysicalNamesAndFollowsSwitchToBlog` and `FixtureDomainSchemaTest` (a real database) | WP-012 |
| 39 | Settings screens | `Settings\SettingsPageRegistrar` (a mapped capability key, no default), `Settings\SettingsRegistrar` and the builders under `Settings\` | host-specific | `FieldRendererTest` (coded), `SettingsPageRegistrarAccessTest::takesAMappedKeyWithNoDefault` (coded) | WP-008 |
| 40 | Privacy providers | `Privacy\PrivacyRegistrar` with `Privacy\Contract\PersonalDataProviderInterface` | host-specific | `PrivacyRegistrarTest::registeredExporterFilterDispatchesToTheProviderEndToEnd` (coded) | WP-006 |
| 41 | The host's Inertia bootstrap | `Http\Inertia\InertiaAdapter` | host-specific | `InertiaAdapterWireTest::assetVersionSkewOnAGetVisitReturns409WithLocation` (coded) | WP-007 |
| 42 | Library versions across products on one site | `Runtime\WpLibraryVersionNotice` (`@internal`), the WordPress implementation of `LibraryVersionNoticeInterface` (FW-016) | host-specific | `WpLibraryVersionNoticeTest::aNonAdministratorNeverSeesTheNotice` | WP-011 |
| 43 | Host CSRF attributes | none: `Security\Attribute\Nonce` leaves; routes declare `#[Csrf]` (FW-021) | host-specific | `NoParallelAuthenticationTest::noRequestAuthenticatorNoWpHttpKernelNoNonceAttributeNoCsrfGuard` | WP-004 |

**Class E: asymmetric between hosts**

| # | Framework port | WordPress end | Mark | Proof | Owner |
|---|---|---|---|---|---|
| 44 | `HostKernelInterface` | `Runtime\WpKernel`, the abstract base of each product's `final class Kernel`, with the static entries keyed by `static::class` | `@experimental` (framework) | `KernelSignatureTest::theBaseImplementsTheStaticContract` and `KernelSlotPerProductTest::twoProductKernelsKeepTheirOwnInstance` | WP-011 |
| 45 | `ModuleLoaderInterface` | the framework's `ModuleLoader`, driven by the module rows that the consumer's composition passes; the package ships no loader class | `@experimental` (framework) | `BuildOrderTest::theStepsRunInTheDocumentedOrder` | WP-011 |
| 46 | `ServiceLoaderInterface` | refused: `ServiceDiscovery` (FW-022) is the one discovery and reads a plugin directory like any other, so a host loader adds a second scan | `@experimental` (framework) | `NoSecondDiscoveryTest::noClassImplementsServiceLoaderInterface` | WP-006 |

### Public API fixed by this record

The framework contracts give every method of the ends below. This table gives the class, the declaration and the constructor that the kit factories call, as the owner record fixes them. Where this record owns the class, the table is the definition. Where another record owns it, the owner's signature is the definition and this table repeats it.

| Class | Declaration | Constructor |
|---|---|---|
| `Runtime\WpComponentNameResolver` | `final readonly class WpComponentNameResolver implements ComponentNameResolverInterface`; `public function nativeComponent(): string` returns `$component->componentName()` | `__construct(HostComponentContextInterface $component)` |
| `Runtime\WpFacadeLoader` | `final readonly class WpFacadeLoader implements FacadeLoaderInterface`; `public function getDefinitions(): array` checks every facade and returns `array<string, class-string<FacadeInterface>>`, each class once by short name, whose values go to `KernelPasses::register()` (WP-011) | `__construct(string $productKernel, string $facadeBase, string $hookFacade, array $facades)`; `$facades` is `list<class-string<FacadeInterface>>` |
| `Runtime\WpKernel` | `abstract class WpKernel implements KernelInterface` (WP-011) | none: each product declares `final class Kernel extends WpKernel` |
| `Runtime\WpProductOptions` | `final readonly class WpProductOptions` (WP-011) | see WP-011 |
| `Database\WpTransactionManager` | `final readonly class WpTransactionManager implements TransactionManagerInterface`; `executeAtomic(callable $operation): mixed`; `executeGraceful(callable $operation): mixed` | `__construct(WpdbConnectionAdapter $connection)` |
| `Database\WpdbConnectionAdapter` | adds `public function transactionDepth(): int`, the number of open transaction or savepoint levels | unchanged |
| `Http\Auth\WpAuthenticator` | `final class WpAuthenticator implements AuthenticatorInterface`; `check(): bool` is true only for a logged-in WordPress user with a positive id; `isStateless(Request $request): bool` is `@internal` and answers the per-process verdict for every `Request` the factory built (WP-008 rule 7) | `__construct(?Closure $bearerTokenCheck = null, ?LoggerInterface $logger = null)` |
| `Http\Security\WpXsrfCookieGuard` | `@internal` listener of WP-004 that removes the `XSRF-TOKEN` cookie from every response and never the `_middag_csrf_token` attribute | see WP-004 |
| `Security\WpCapabilityChecker` | `final readonly class WpCapabilityChecker implements CapabilityCheckerInterface`; `isGranted(CapabilityRequirement $requirement): bool` calls `current_user_can()` (`capabilities.php:913`) with the mapped capability (WP-008) | `__construct(WpCapabilityMap $map, ?LoggerInterface $logger = null)` |
| `Security\WpCapabilityMap` | `final readonly class WpCapabilityMap`; `capabilityFor(string $domainKey): ?string`; `isObjectScoped(string $domainKey): bool`; `all(): array` (WP-008) | `__construct(array $capabilities, array $own, array $objectScoped = [])`; it throws `InvalidArgumentException` when the map is not a bijection onto `$own` or names a core or WooCommerce capability |
| `Security\WpNonceVerifier` | `final class WpNonceVerifier extends AbstractCsrfTokenVerifier`; `getToken(Request $request, string $tokenId): string`; `actionFor(Request $request, string $tokenId): string` (`wp_rest` on REST, `<componentName>:<tokenId>` on pages); `actionUrl(string $url, string $tokenId): string`; `statelessRequestIsValid()` is the one framework hook it answers, and `isRequestValid()` is the framework's, `final` (WP-004) | `__construct(HostComponentContextInterface $component, WpAuthenticator $authenticator)` |
| `Http\WpResponseEmitter` | `final class WpResponseEmitter implements ResponseEmitterInterface`; `emit(Response $response): void` (WP-007) | `__construct(?LoggerInterface $logger = null, bool $inAdminShell = false)` |
| `Http\Session\WpSessionStorage` | `final class WpSessionStorage implements HostSessionStorage` (WP-013) | `__construct(HostComponentContextInterface $component, RequestStack $requests, WpAuthenticator $authenticator, int $anonymousIdleTtl = 7200, int $anonymousMaxLifetime = 43200, int $maxPayloadBytes = 65536, int $maxAnonymousPayloadBytes = 8192, ?string $sapi = null, ?Closure $headersSent = null, ?Closure $sendHeader = null)`; the last three are internal test seams outside the compatibility promise |
| `Mail\WpMailTransport` | `final class WpMailTransport extends AbstractHostTransport`; `protected function acceptedRecipients(Email $email): array`; `protected function deliver(Email $email, Envelope $envelope): void`; `__toString(): string` is `wordpress://wp_mail` | `__construct(?EventDispatcherInterface $dispatcher = null, ?LoggerInterface $logger = null)` |
| `Http\Client\WpDestinationGuard` | `final class WpDestinationGuard implements DestinationGuardInterface`; `pin(string $host, string $url): string`; `assertConnected(string $ip, string $url): void` | `__construct(?\Closure $resolve = null)`; `$resolve(string $host): string` is the DNS seam, default `gethostbyname` |
| `Cache\WpObjectCacheAdapter` | `final class WpObjectCacheAdapter extends AbstractAdapter` | `__construct(string $group, string $namespace = '', int $defaultLifetime = 0, int $noExpiryTransientLifetime = 2592000)`; an empty `$group` throws, there is no default group |
| `Translation\WpTranslator` | `final readonly class WpTranslator implements TranslatorInterface, TranslationProbeInterface`; `trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string`; `getLocale(): string`; `has(string $id, ?string $domain = null, ?string $locale = null): bool` | `__construct(HostComponentContextInterface $component, ?string $textDomain = null, array $extraDomains = [])`; the text domain defaults to the component name |
| `Database\Schema\WpDbDeltaSchemaBuilderAdapter` | `final class WpDbDeltaSchemaBuilderAdapter implements SchemaBuilderAdapterInterface` | `__construct(\wpdb $wpdb, WpTableNames $tables, SchemaBuilder $builder)` |
| `Persistence\VersionTracker` | `class VersionTracker implements VersionTrackerInterface` | `__construct(string $optionName)` |
| `Bus\WpActionSchedulerTransport` | `final class WpActionSchedulerTransport implements TransportInterface`; `send(Envelope $envelope): Envelope`; `get(): iterable` is always empty; `ack()` and `reject()` do nothing (WP-010) | `__construct(string $name, string $hook, string $group, SerializerInterface $serializer)` |
| `Bus\WpActionReceiver` | `final class WpActionReceiver implements ReceiverInterface` (`@internal`); `get(): iterable`; `ack(Envelope $envelope): void`; `reject(Envelope $envelope): void` (WP-010) | `__construct(string $transport, SerializerInterface $serializer, LoggerInterface $logger, Closure $clock, array $rows)` |
| `Bus\WpFailureTransport` | `final class WpFailureTransport implements TransportInterface, ListableReceiverInterface` (WP-010) | `__construct(\wpdb $wpdb, string $table, SerializerInterface $serializer, LoggerInterface $logger)` |
| `Bus\WpActionSchedulerTransportFactory`, `Bus\WpFailureTransportFactory` | `final class` implementing `TransportFactoryInterface` for the DSNs `wp-action-scheduler://default` and `wp-failure://default?table=<name>` (WP-010) | see WP-010 |
| `Bus\WpRecurringProjection` | `final class WpRecurringProjection`; `public static function plan(RecurringCommandCatalog $catalog, string $component, ?Closure $cronProbe = null): array` returns `list<WpScheduledCommand>` (WP-010) | none |
| `Bus\WpRecurringScheduler`, `Bus\WpMessengerHooks`, `Bus\FailedMessagesConsole` | `@api` classes of WP-010; `WpRecurringScheduler::clear(string $component): void` is a static method that holds no state | see WP-010 |
| `Runtime\WpBootstrap` | `final class WpBootstrap implements BootstrapInterface`; `configure(ContainerBuilder $builder): void`; `platform(): string`; `getProjectRoot(): string`; `getOptions(): array` (WP-011) | `__construct(HostComponentContextInterface $component, WpProductOptions $options)` |
| `Runtime\WpContainerCache` | `final readonly class WpContainerCache`; `static keyFor(string $componentName, string $pluginVersion, string $environment, bool $debug, string $basePath, string $libraryFingerprint): string` (WP-011) | `__construct(HostComponentContextInterface $component, ?string $directory, string $key, bool $debug)` |
| `Runtime\WpLibraryVersionNotice` | `final class WpLibraryVersionNotice implements LibraryVersionNoticeInterface` (`@internal`); `notify(LibraryVersionMismatch $mismatch): bool`; `render(): void` (WP-011) | bound by `WpBootstrap::configure()` |
| `Database\WpTableNames`, `Database\Schema\WpMigrationRunner`, `Database\Schema\WpSchemaUpgrader` | `@api` classes of WP-012; `WpMigrationRunner::make(SchemaBuilder $builder, WpDbDeltaSchemaBuilderAdapter $adapter, VersionTrackerInterface $tracker): self`; `WpSchemaUpgrader::forProduct(WpProductOptions $options, array $schemaClasses): self`, `isBehind(): bool` and `run(): void` | see WP-012 |
| `Logging\WpErrorLogLogger` | `final class WpErrorLogLogger extends AbstractLogger`; `log(mixed $level, string\|\Stringable $message, array $context = []): void` | `__construct(string $channel, ActorResolverInterface $actor, OriginResolverInterface $origin, bool $debug = false)` |
| `Logging\WpActorResolver` | `final readonly class WpActorResolver implements ActorResolverInterface`; `resolve(): string` | `__construct(HostComponentContextInterface $component)` |
| `Logging\WpOriginResolver` | `final readonly class WpOriginResolver implements OriginResolverInterface`; `resolve(): string` | `__construct(HostComponentContextInterface $component)` |
| `Http\WpExceptionRenderer` | `final readonly class WpExceptionRenderer extends DefaultExceptionRenderer`; `render(...)` with the signature of FW-010 | `__construct(WpDebug $debug)`, with `WpDebug` from the runtime factory `WpDebug::fromConstants()` (WP-009) |

Rules for the classes this record owns:

- **`WpFacadeLoader`.** `getDefinitions()` reads the slot of every facade class with `AbstractFacade::slotOf()` and refuses a class on the default slot, `HookFacade` without a subclass included, with `LogicException` naming the product kernel and the class (WP-011, FW-022). It returns the classes keyed by short name, as the port states from framework rc.12, and refuses two distinct classes with one short name with `LogicException` naming both. The loader is the second implementation of `FacadeLoaderInterface`; the framework keeps its mark until its kit has a piece for it.
- **`WpTransactionManager`.** `executeAtomic()` runs the operation in `$connection->transaction()` and lets the exception propagate after the rollback. `executeGraceful()` follows the contract of the interface: when `$connection->transactionDepth()` is 0 before the call, a failure is rolled back and the `Throwable` is returned; when it is above 0, the `Throwable` is rethrown, so the outer boundary decides. A nested boundary runs in a savepoint: its failure undoes its own work alone and does not doom the outer transaction, which may catch the failure and commit; a failure of the outer boundary rolls back everything, the work of a nested boundary that succeeded included. The transaction belongs to the connection, not to the adapter: its depth and state live on the `$wpdb` object, so every adapter over it shares them, and a boundary another product opens inside this one (each product's container has its own adapter over the one global `$wpdb`) is a savepoint, never a `START TRANSACTION` that would commit the open work; the savepoint is named from the shared depth, so its name is unique on the connection. A deadlock, a DDL statement, a lock wait timeout when `innodb_rollback_on_timeout` is ON, or a session the server dropped ends the whole transaction on the server: the savepoint's rollback or release then fails with `WordPressDatabaseException`, no nested boundary opens, every write through the adapter is refused, and the outer boundary rolls back and throws instead of committing; its message says that work before and after that point may be committed. With InnoDB's default (`innodb_rollback_on_timeout` OFF), a lock wait timeout rolls back only its statement and the transaction goes on. A deadlock, or a timeout that ends the transaction, that the work catches is recorded from the error number of a statement the adapter sent. wpdb reconnects on its own after the server dropped the session and runs the statement again on the new one, in autocommit: the adapter records the session id at `START TRANSACTION` (`mysqli_thread_id()`, a local call) and compares it before and after each savepoint statement, the `COMMIT` and each write, so a changed session ends the transaction; a write that met the dropped session was already committed on the new one. A read/write-splitting drop-in (HyperDB, LudicrousDB) that points the handle at a replica for a read inside a boundary changes the session id (as does a drop-in that cannot answer `SELECT CONNECTION_ID()`), so the boundary fails closed under it. A savepoint statement, the `COMMIT` or the rollback of a failed boundary that fails, or that the session check stops, rolls back the whole transaction with a plain `ROLLBACK` sent through `$wpdb->query()` before the exception is thrown, at any depth: a nested boundary that cannot roll back to its savepoint on the recorded session escalates to the full rollback and marks the transaction ended. Such a drop-in reads `ROLLBACK` as a write, as it reads every statement that is not a `SELECT`, `SHOW`, `DESCRIBE` or `EXPLAIN`, and sends it to the primary that holds the transaction, so a failed boundary never leaves that transaction open for the next `START TRANSACTION` to commit; on a session wpdb replaced, the `ROLLBACK` is a no-op; and the id is a per-server counter, so a new session after a restart or a failover may get the recorded one, which this check then misses. `execute()` refuses inside a boundary DDL (`CREATE`, `ALTER`, `DROP`, `TRUNCATE`, `RENAME`, the `TEMPORARY` forms included, although they do not commit) and every statement that ends the open transaction or may end it, read by its first keyword: transaction control (`COMMIT`, `ROLLBACK`, `BEGIN`, `START`, `RELEASE`, `XA`, and a `SET` of `autocommit` in any scope, quoted or not), the statements MySQL 8.4 and MariaDB 11.4 commit the open transaction before (`LOCK`, `UNLOCK`, `OPTIMIZE`, `ANALYZE`, `REPAIR`, `CHECK`, `FLUSH`, `GRANT`, `REVOKE`, `RESET`, `INSTALL`, `UNINSTALL`, `IMPORT`, `LOAD INDEX`, `CACHE INDEX`, `SET PASSWORD`, `STOP`, `CHANGE`, `BACKUP`, `SHUTDOWN`), and the statements whose body it does not read (a compound statement outside a routine: `IF`, `CASE`, `WHILE`, `LOOP`, `REPEAT`, `FOR`, `BEGIN NOT ATOMIC` or a block that opens with a label; `CALL`; `EXECUTE`, MariaDB's `EXECUTE IMMEDIATE` included); a `GRANT` or `FLUSH` the server refuses for lack of privilege still commits first. Not guarded: `fetch()` and `fetchAll()`, which are reads; a statement sent straight through `$wpdb`; a second statement a drop-in that allows several per query runs after the first; and a `SAVEPOINT` the work sets with a name of the adapter's (`wp_adapter_sp_<n>`), which replaces the adapter's. The savepoint the outermost boundary holds is the backstop for the statements that end the transaction: its release fails, and the boundary rolls back and throws instead of committing. The outermost boundary holds a savepoint of its own (`wp_adapter_sp_0`) and releases it before the `COMMIT`. DDL, a deadlock, any other implicit commit, a transaction control statement or a write sent straight through `$wpdb`, past the adapter (WordPress core's own writes included, whose error wpdb swallows), ends the transaction without an exception in the work; it is seen when a savepoint's rollback or release fails, the outermost boundary's own included, so the boundary rolls back and throws instead of committing, with or without a nested boundary. A reconnect the session check missed is seen the same way. DDL commits the work before it, and the adapter's writes after it run in autocommit: that work may be committed, as the exception says. A deadlock, a full lock table (1206) or a lock wait timeout that rolls back, from a statement the adapter sent, is recorded from its error number. Atomicity holds only for tables whose engine has transactions: a write to a table without them (MyISAM, on old installs) is not undone by a rollback, and the server only warns. The adapter does not check the engine, which would cost a lookup per write; the renderer of `#[Table]` descriptors writes no `ENGINE`, so a product's tables take the server's default, InnoDB unless the site changed it. A graceful operation must not return a `Throwable`, which would read as a failure: `executeGraceful()` refuses it inside the boundary with a `LogicException` whose previous is the returned value, so the work is rolled back and the refusal is returned at depth 0 and rethrown when nested; `executeAtomic()` returns whatever the operation returns.
- **`WpComponentNameResolver`.** The native component of a WordPress plugin is its slug, which is `componentName()` of the plugin's own context.

### Kit answers

A capability method picks between two assertions of the kit and never skips a clause. The answers of the WordPress subclasses:

| Kit class | Factory and capability answers |
|---|---|
| `CsrfTokenVerifierConformanceTestCase` | `honoursTokenId()` is `true`: the nonce action is built from the token id (WP-004). `newSession()` returns a `Request` for a user set with `wp_set_current_user()` and a session token, with a login cookie, so `WpAuthenticator::isStateless()` is false. |
| `CacheAdapterConformanceTestCase` | `persistsAcrossInstances()` is `true` on both backends (`wp_cache_*` with a persistent object cache, transients without). `createMisconfigured()` returns a closure that builds `WpObjectCacheAdapter` with an empty group, which throws. The two backends have one subclass each. |
| `MailTransportConformanceTestCase` | `acceptedRecipients()` is To, Cc and Bcc. `delivered()` reads the `pre_wp_mail` capture of the test (WP-012). |
| `HttpClientDecoratorConformanceTestCase` | `createDecoratedClient()` builds `GuardedHttpClient` over the given inner client with `new WpDestinationGuard($resolve)`. |
| `HostSessionStorageConformanceTestCase` | `WpSessionStorageConformanceTest` (logged in) and `WpAnonymousSessionStorageConformanceTest` (anonymous), on a real WordPress; `createStorage()`, `closeHostSession()` and `persistedAttribute()` answer as WP-013 fixes them. |
| `AccessConformanceTestCase` | Two pairs of subclasses run it, each building its gate from the container a fixture product compiles. On the unit stubs, `WpKernelAccessConformanceTest` (admin requests) and `WpRestAccessConformanceTest` (REST requests) act through the stubs' user state: `actAsUser()` sets the stubbed login, user id and capability table, and the nonces are the stubs'. On a real WordPress, `WpKernelAccessOnWordPressTest` and `WpRestAccessOnWordPressTest` (`tests/Integration/Conformance`) act through `wp_set_current_user()`: kit id 1 is the site's administrator, any other id a subscriber created with that id, a granted key is the mapped plugin-own capability added to that user with `add_cap()`, the nonces are WordPress's, and the REST requests are real `WP_REST_Request` objects. A WordPress user id is an integer, so `theIdKeepsItsTypeForAnIntegerAndForAUuid` cannot hold for its string ids: `actAsUser()` marks them skipped, the one open exception to rule 4 until the framework kit offers an integer-only answer. |
| `ResponseEmitterConformanceTestCase` | `hostBootstrapFile()` is `tests/Conformance/Fixture/emitter-bootstrap.php`; `emitterExpression()` is `new \Middag\WordPress\Http\WpResponseEmitter()`. |
| `HostReceiverConformanceTestCase` | `createReceiver()` returns `WpActionReceiver` over rows that the test inserts; `insertUndecodableRow()` adds a row whose body does not decode (WP-010). |
| `HostTaskFailureSemanticsConformanceTestCase` | `WpHostTaskFailureSemanticsTest`; `runTask()` runs the one-envelope action callback of WP-010 over the given envelope; `runTaskWithFailingBoot()` runs it for a fixture product whose boot throws (WP-011). |
| `BootstrapConformanceTestCase` | `WpBootstrapConformanceTest` builds `new WpBootstrap($component, new WpProductOptions(pluginFile: <fixture>, componentName: 'fixture'))` over a test component (WP-011). |
| `HookfileLoaderConformanceTestCase` | `createLoader($directory)` registers the loader's path filter to return `$directory`. |

### Ports and promise: the text for `API-STABILITY.md`

The file gains the third level, the closed experimental list and the section "Ports". The paragraph that names the extension points names `Http\Controller\AbstractWpController`, `Http\Controller\AbstractWpRestController` and `Runtime\WpKernel`, which each product extends with its own `final class Kernel` (WP-011).

```markdown
### Stability levels

| Annotation | Meaning |
|---|---|
| `@api` | Public and supported. Changes follow "Versioning from 2.0.0". |
| `@internal` | Implementation detail. May change in any release, patches included. |
| `@experimental` | Public and documented. May change in an incompatible way in a MINOR, never in a PATCH. Not covered by the deprecation cycle. |

Every type carries exactly one of the three tags. A type with none is `@internal`.

#### Experimental types

The list is closed. A test fails when the list and the tags in `src/` differ.

| Type | Why | Leaves the list when |
|---|---|---|
| `Database\WpTransactionManager` | implements `TransactionManagerInterface` | the framework promotes it |
| `Runtime\WpComponentNameResolver` | implements `ComponentNameResolverInterface` | the framework promotes it |
| `Runtime\WpFacadeLoader` | implements `FacadeLoaderInterface` | the framework promotes it |
| `Runtime\WpKernel` | implements `HostKernelInterface` | the framework promotes it |

A type enters the list only if it has never been `@api` in a stable release, and the CHANGELOG
says so. A type leaves it, and becomes `@api`, in a MINOR.

### Ports

Every contract that the framework calls and a host implements has one row: the class
(A to E), the WordPress class, the mark and the conformance test that proves it.

| Class | Promise | Meaning |
|---|---|---|
| A | full | The standalone default and both adapters implement the contract. |
| B | full, "host port" | A host-side port with two implementations. |
| B, one end | `@experimental` | A host-side port with fewer than two implementations. |
| C | full | A service the standalone provides. WordPress binds an end or leaves the default, and the row says what WordPress offers instead. |
| D | full, "host-specific" | A concept both adapters have and the framework does not promise as portable. |
| E | `@experimental` | The adapters shape the contract differently. |

Every class A port and every two-ended class B port is proved by a conformance class of the
framework that this package extends; the tests find each subclass by the kit class it extends. A new kit class arrives in a
MINOR of the framework and the adapter extends it in its next MINOR. A new clause in an
existing kit class arrives in a MAJOR.
```

### Rules that bind the table to the code

- `WpBootstrap::configure()` binds every row of classes A to C that has a WordPress class and is not a consumer binding (rule 7).
- The consumer passes its values in `WpProductOptions`: the cache group, the text domain, the table prefix, the failure table and the `WpCapabilityMap` of its own capabilities. The base kernel passes its facade base, hook facade and discovered facades to `WpFacadeLoader` (WP-011).
- Row 33 is registered by `configure()` only through the WP-010 entry points. This record does not repeat their arguments.

## Symfony reference

Versions (7.4 / 8.1): `symfony/mailer`, `symfony/mime`, `symfony/messenger`, `symfony/translation`, `symfony/scheduler` v7.4.24 / v8.1.12; `symfony/http-client`, `symfony/http-foundation`, `symfony/cache`, `symfony/http-kernel`, `symfony/dependency-injection` v7.4.25 / v8.1.13; `symfony/security-csrf` v7.4.25 / v8.1.0; `symfony/routing` v7.4.24 / v8.1.5; `symfony/translation-contracts`, `symfony/http-client-contracts`, `symfony/cache-contracts` v3.8.1 on both. Every line was opened in both trees; the 7.4 lines come from the kernel worktree and the 8.1 lines from the `vendor-check` v8.1 trees (not the framework checkout, which holds v8.1.5 and shifts several lines). A path with one number is the same line on both.

| Behaviour | Reference (7.4 / 8.1) | Differs |
|---|---|---|
| A mail transport is `send(RawMessage, ?Envelope)`; `AbstractTransport::send()` builds the envelope and calls `doSend()` | mailer `Transport/TransportInterface.php:27`, `:32`; `Transport/AbstractTransport.php:31`, `:61`, `:106` | none |
| A bare `RawMessage` without an explicit envelope is refused by `Envelope::create()` | mailer `Envelope.php:36`; mime `RawMessage.php:19`; mime `Email.php:26`, `:66`, `:197`, `:221` | none |
| `TransportException` is the failure of a mail transport and of the HTTP client | mailer `Exception/TransportException.php:17`; http-client `Exception/TransportException.php:19` | none |
| The HTTP client contract and the `resolve` option that pins an address | http-client-contracts `HttpClientInterface.php:24`, `:66`, `:113` | none |
| The Symfony guard decorates a client and pins the checked address | http-client `NoPrivateNetworkHttpClient.php` 7.4 `:34`, `:51` / 8.1 `:30`, `:52` | **differs**: 8.1 adds the `$allowList` parameter |
| The redirect loop of the guard | 7.4: inside `NoPrivateNetworkHttpClient::request()`. 8.1: `Internal/FollowRedirectsTrait.php:23`, `:25`, marked `@internal` | **differs**: `GuardedHttpClient` copies the loop and uses only public API (`AsyncDecoratorTrait.php:24`) |
| `MockHttpClient` is the test double that WordPress tests use in place of the `pre_http_request` filter | http-client `MockHttpClient.php:27` | none |
| A cache adapter implements `doFetch`, `doHave`, `doClear`, `doDelete` and `doSave`; the constructor is `protected`; `enableVersioning()` bumps a namespace version | cache `Adapter/AbstractAdapter.php:27`, `:39`, `:56`, `:63`, `:70`, `:77`; `Traits/AbstractAdapterTrait.php:87`, `:276`; `Adapter/AdapterInterface.php:25` | none |
| The translator contract takes a locale; the bag and the catalogue answer `has()` | translation-contracts `TranslatorInterface.php:19`, `:64`, `:69`; translation `TranslatorBagInterface.php:19`, `:28`; `MessageCatalogueInterface.php:57`; `Translator.php:34` | none |
| The CSRF manager contract and the clearable storage | security-csrf `CsrfTokenManagerInterface.php:19`, `:31`; `CsrfTokenManager.php:27`, `:40`; `TokenStorage/ClearableTokenStorageInterface.php:17`, `:22` | none |
| The session storage contract and the PHP bridge storage | http-foundation `Session/Storage/SessionStorageInterface.php:22`, `:29`, `:83`; `Session/Storage/PhpBridgeSessionStorage.php:21` | none |
| Response emission: `sendHeaders()` writes `header()` with the replace flag, `sendContent()`, `send()`; `StreamedResponse` streams | http-foundation `Response.php` 7.4 `:316`, `:354`, `:386`, `:400` / 8.1 `:322`, `:359`, `:391`, `:405`; `StreamedResponse.php:95`, `:113` | line shifts only |
| A request is built from globals | http-foundation `Request.php` 7.4 `:298` / 8.1 `:340` | line shift only |
| The URL generator contract extends the context contract; `Route` upper-cases methods | routing `Generator/UrlGeneratorInterface.php:32`, `:79`; `RequestContextAwareInterface.php:14`, `:19`, `:24`; `Route.php:191` | none |
| A Messenger transport is a sender plus a receiver; a receiver yields, acks and rejects; a listable receiver lists and finds | messenger `Transport/TransportInterface.php:20`; `Transport/Sender/SenderInterface.php:20`, `:32`; `Transport/Receiver/ReceiverInterface.php` 7.4 `:21`, `:46`, `:53`, `:60` / 8.1 `:21`, `:48`, `:55`, `:62`; `Transport/Receiver/ListableReceiverInterface.php:23`, `:32`, `:39` | **differs**: 8.1 documents an optional `$fetchSize` as a comment in `get()`; the adapter signature is `get(): iterable` on both |
| The Worker and the official retry and failure listeners | messenger `Worker.php` 7.4 `:49`, `:85` / 8.1 `:53`, `:97`; `EventListener/SendFailedMessageForRetryListener.php:36`, `:47`; `EventListener/SendFailedMessageToFailureTransportListener.php:28`, `:37`; `Stamp/DelayStamp.php` 7.4 `:17` / 8.1 `:19`; `Transport/InMemory/InMemoryTransport.php:28` | line shifts only |
| The schedule that the host projects, and its two triggers | scheduler `Schedule.php:22`, `:44`; `Trigger/CronExpressionTrigger.php:24`; `Trigger/PeriodicalTrigger.php:16` | none |
| `ErrorListener` logs a failed request once | http-kernel `EventListener/ErrorListener.php:34`, `:48`, `:77` | none |
| The compiled container is dumped by `PhpDumper` and cached by `ConfigCache` | dependency-injection `Dumper/PhpDumper.php` 7.4 `:53`, `:131` / 8.1 `:55`, `:133`; config `ConfigCache.php:28` | line shifts only |

Behaviour that differs between 7.4 and 8.1 touches the table in two places. The HTTP redirect loop is `@internal` on 8.1, so the WordPress guard uses the framework's own `GuardedHttpClient` and never the Symfony trait. The `ReceiverInterface::get()` comment changes nothing in the adapter signature. Everything else in this record behaves the same on both lines.

WordPress 6.9.4 host references (`/wp-includes` unless the path says otherwise):

| Behaviour | WordPress reference | Used by |
|---|---|---|
| The REST cookie check: a nonce is read from `_wpnonce` or `X-WP-Nonce`, a missing one makes the request anonymous, an invalid one is a 403, and the check is skipped when another authentication logged the user in | `rest-api.php:1109`, `:1120`, `:1128-1131`, `:1136`, `:1141`, `:1149` | rows 10, 11 |
| The cookie status that tells a cookie entry from an application password | `rest-api.php:1164`, `:1174`, `:1189`; `default-filters.php:333-341`, `:507-509`; `user.php:521`, `:5100` | rows 10, 11 |
| The `permission_callback` is called by `WP_REST_Server` during dispatch, after the authentication filter | `rest-api/class-wp-rest-server.php:172`, `:197`, `:1258-1259`; `rest-api.php:34` | rows 10, 35 |
| A nonce is a hash of the tick, the action, the user id and the session token | `pluggable.php:2438`, `:2468-2500`, `:2531-2542`; `user.php:3631` | row 11 |
| Session tokens are user meta, with no PHP session | `class-wp-session-tokens.php:16`; `class-wp-user-meta-session-tokens.php:17` | row 20 |
| A capability is checked for the current user, with meta capabilities mapped to primitive ones | `capabilities.php:45`, `:913`, `:1010` | row 10 |
| Admin menu pages take a capability | `wp-admin/includes/plugin.php:1391` | rows 10, 35 |
| `wp_unslash()` removes the slashes that WordPress adds to the superglobals | `formatting.php:5813` | rows 12, 35 |
| `wp_mail()` takes Cc and Bcc as headers, one attachment list and an embeds list | `pluggable.php:189`, `:290`, `:368`, `:463` | row 13 |
| The outbound URL check, and the block-external switch and host allow list | `http.php:563`; `class-wp-http.php:880-930`; `class-wp-http.php:896`, `:921` | row 16 |
| `WP_Http::request()` is one blocking call that applies the three filters, streams only to a file, and has no concurrent response objects | `class-wp-http.php:169`, `:230`, `:252`, `:277`, `:310`, `:355`, `:467` | discarded alternative, row 16 |
| The CA bundle that WordPress ships and the `https_ssl_verify` filter | `class-wp-http.php:19`, `:229`, `:397`; `class-wp-http-curl.php:125` | row 16 |
| A persistent object cache is detectable; without it `wp_cache_*` lasts one request | `load.php:810`; `cache.php:108`, `:151`, `:190`, `:298` | row 15 |
| Transients carry their own expiry in the options table | `option.php:1431`, `:1509` | row 15 |
| Locale switching around a lookup | `l10n.php:30`, `:124`, `:1835`, `:1876`; `l10n.php:726`, `:999`, `:1443` | row 14 |
| `dbDelta()` creates tables and adds or changes columns and indexes, and never drops a column | `wp-admin/includes/upgrade.php:2907`, `:3208`, `:3235`, `:3312` | row 19 |
| `$wpdb` runs statements and prepares them; `_real_escape()` escapes a string with the connection charset and hides its `%`, which the `query` filter restores | `class-wpdb.php:55`, `:1271`, `:1458`, `:2214`, `:2230`, `:2413` | rows 6, 21 |
| Options, the uploads directory and the maintenance drop-in | `option.php:78`, `:847`; `functions.php:2330`, `:2371`; `load.php:437` | rows 3, 4, 8 |
| The current user and the login URL | `pluggable.php:27`, `:69`, `:1258`; `user.php:726`; `general-template.php:446` | rows 9, 10 |
| The environment type and the debug switch | `load.php:250`, `:578`; `default-constants.php:92` | rows 26, 31 |
| The request kinds that an origin resolver tells apart | `load.php:1356`, `:1781`, `:1915` | row 30 |
| `plugins_loaded` fires once per request after every plugin file is loaded, and activation hooks are registered per plugin file | `wp-settings.php:593`; `plugin.php:879`, `:902`, `:933` | rules 6, 7 |
| `wp_schedule_single_event()` is the WP-Cron call; Action Scheduler is a separate package and its functions (`as_enqueue_async_action`, `as_schedule_single_action`, `as_schedule_cron_action`) are cited by name | `cron.php:39` | rows 33, 34 |
| Hash of a password for a WordPress user, and the site-keyed hash | `pluggable.php:2747`, `:2713` | rows 24, 25 |

## Deliberate exceptions

| Exception | Reason |
|---|---|
| `ServiceLoaderInterface` is refused. | `ServiceDiscovery` scans a directory and a plugin directory is a directory. A host loader would be a second scan beside it. The test `NoSecondDiscoveryTest` fails on a class that implements the interface or on a registrar that scans a directory itself. |
| `ModuleLoaderInterface` has no WordPress class. | The framework's `ModuleLoader` takes the rows the consumer builds. A WordPress loader would copy it. |
| Class C ports of rows 24 to 27 stay on the framework default. | WordPress offers no better answer than the default for a hasher, a webhook signature check, an error reporter and a profiler. The documentation says what it offers instead. |
| Eleven ports are proved by a test of this package and not by a kit piece. | FW-024 ships no kit piece for them (rule 5). The rows name the tests, and a kit piece that arrives replaces the test in the next MINOR. |
| Four types are `@experimental` in a package that otherwise carries the full promise. | Three are the one-ended class B ends and one implements the class E `HostKernelInterface`. Each has a WordPress class and a test, so no type is experimental for want of an implementation (rule 2). |
| The host HTTP client is `GuardedHttpClient` over Symfony's client, so the filters `pre_http_request`, `http_request_args` and `http_response` do not fire. Discarded alternative: a client over `WP_Http` that keeps those filters. | `WP_Http::request()` blocks and returns the whole response, streams only to a file, and offers no concurrent response objects (`class-wp-http.php:169`, `:230`, `:310`, `:355`). The alternative loses streaming and concurrency, and a decorator over it checks an address that the transport can then replace by resolving again. A plugin test suite uses `MockHttpClient` in place of the filter. |
| The nonce action is built from the plugin's component name and the token id, except on REST, where the action is `wp_rest`. | Two plugins that both use the default token id would accept each other's nonce for the same user. The prefix keeps the check per plugin, so a nonce of one plugin never validates in another. |
| The protected store (row 8) defaults to a directory under uploads, which the web server serves. | The uploads directory is the one place WordPress needs writable on every host, as for the container dump (WP-011). The store applies the dump's controls: three deny files for Apache and IIS, the documented nginx rule, modes, no link, no directory of another user. A product exposes `privateDirectory` as a constant, which the site points outside the web root where the host allows it. That a stored file answers 403 or 404 over a real web server is proved with the web servers of the CI (`PrivateStoreNotServedTest::aStoredFileAnswers403Or404OverHttp`): the `php -S` server of the integration suite reads no deny file. Apache reads the `.htaccess` only under `AllowOverride AuthConfig` or `All`; with `None` it serves the file, so that proof runs Apache with `AllowOverride None` too and expects the server-level rule the documentation gives, and the store refuses script extensions so a server without any rule has no script to run, and page extensions (`html`, `htm`, `xhtml`, `xht`, `svg`, `svgz`, `xml`, `xsl`) so it has no same-origin page to serve. The default directory name ends with 128 random bits the site stores once in the option `middaglib_private_store_segment` (never autoloaded, never in a URL), so a stored file's URL cannot be derived from the public plugin slug, and the area directory holds the deny files too, so it lists no store. The store gives no confidentiality or integrity beyond the web server's denial and the file modes: nothing is encrypted and nothing carries a MAC; a product encrypts a secret itself. |
| `WpTransactionManager::executeGraceful()` rethrows from a nested boundary, although savepoints could neutralise the failure. | The contract of the interface says a nested boundary rethrows. A caller that holds the outer boundary decides. |
| Row 21: when the server ended the transaction, a failed nested boundary throws a host-defined `WordPressDatabaseException`, whose previous is the operation's `Throwable`, in place of rethrowing that `Throwable`; so does a boundary whose session changed. | The contract says a nested boundary rethrows the same `Throwable`. Here its savepoint's rollback failed, so its work and the outer work are not undone as the caller would read from the original failure: the exception tells that the transaction is gone, and the original stays reachable as its previous. |

## Tests that prove it

All tests live under `tests/` of `middag-io/wordpress`. A row that names a kit subclass names its first factory, because the clauses are inherited `final` methods of the kit class in `Middag\Framework\...\Conformance`. "Coded" means the test exists on the branch of this record.

| Clause | Test | State |
|---|---|---|
| Rule 1: every framework port has a row with a WordPress end or a stated refusal | tests/Tooling/PortMatrixTest::everyFrameworkPortHasARowWithAWordPressEndOrARefusal | planned |
| Rule 1: the matrix in `API-STABILITY.md` equals the table of this record | tests/Tooling/PortMatrixTest::theApiStabilityMatrixEqualsTheTable | planned |
| Rule 2: class D types are `@api` and labelled host-specific; class E and one-ended class B types are `@experimental` and nothing else is | tests/Tooling/PortMatrixTest::marksFollowTheClassOfThePort | planned |
| Rule 3: the experimental list is exactly the four types | tests/Tooling/ExperimentalListTest::theExperimentalListIsExactlyTheFourTypes | planned |
| Rule 3: every type carries exactly one of the three tags | tests/Tooling/ApiStabilityListTest::everyTypeInSrcCarriesExactlyOneStabilityTag | coded |
| Rule 3: the `@api` list is the `@api` types of `src/` | tests/Tooling/ApiStabilityListTest::theListedPublicSurfaceIsExactlyTheApiTypesInSrc | coded |
| Rule 5: every port without a kit piece names a package test that exists | tests/Tooling/PortsWithoutAKitPieceTest::everyPortWithoutAKitPieceNamesAPackageTest | planned |
| Rule 4: every kit piece has one `final` subclass of the package, and none skips or overrides a clause | tests/Tooling/KitCoverageTest::everyKitPieceHasAFinalWordPressSubclass | planned |
| Rule 4: no kit subclass, found by its parent class anywhere under `tests/`, calls a skip or an incomplete marker | tests/Architecture/NoSkippedClauseTest::noKitSubclassSkipsAClause | planned |
| Row 2: host component context kit | tests/Conformance/WpComponentContextConformanceTest::createContext | coded |
| Row 2: the context exposes its values | tests/Runtime/WpComponentContextTest::exposesTheConfiguredValues | coded |
| Row 3: config resolver kit | tests/Conformance/WpConfigResolverConformanceTest::createResolver | coded |
| Row 3: the resolver order of variable, option, default | tests/Config/WpConfigResolverTest::envVarWinsOverOptionAndDefault | coded |
| Row 4: maintenance gate kit | tests/Conformance/WpMaintenanceGateConformanceTest::createGate | coded |
| Row 4: the gate follows the drop-in timestamp | tests/Runtime/WpMaintenanceGateTest::isUnderMaintenanceWhenDropInTimestampIsRecent | coded |
| Row 5: hookfile loader kit | tests/Conformance/WpHookfileLoaderConformanceTest::createLoader | coded |
| Row 5: discovery over content, theme and filtered paths | tests/Runtime/Loader/WpHookfileLoaderTest::testDiscoverFindsContentAndThemeAndFilterPathsInOrder | coded |
| Row 6: connection and dialect kit, on a real WordPress over MySQL and MariaDB | tests/Integration/Database/WpdbConnectionDialectConformanceTest::createConnection | coded |
| Row 6: a capability the adapter does not know answers false | tests/Database/WpdbConnectionAdapterTest::supportsAnswersFalseForACapabilityTheAdapterDoesNotKnow | coded |
| Row 6: the adapter reports the transaction depth of nested calls | tests/Database/WpdbConnectionAdapterTest::transactionDepthCountsNestedCalls | coded |
| Row 7: version tracker kit, on the stubs and on a real WordPress | tests/Persistence/WpVersionTrackerConformanceTest::createTracker, tests/Integration/Persistence/WpVersionTrackerOnWordPressTest::createTracker | coded |
| Row 7: the version round-trips through the option | tests/Persistence/VersionTrackerTest::setVersionRoundTripsThroughTheOption | coded |
| Row 8: filesystem kit over the protected store | tests/Conformance/WpFilesystemConformanceTest::createFilesystem | coded |
| Row 8: a file of the store answers 403 or 404 over Apache and over nginx with the documented rule (the `php -S` server of the integration suite reads no deny file, so the proof runs with the web servers of the CI) | tests/Integration/PrivateStoreNotServedTest::aStoredFileAnswers403Or404OverHttp | planned |
| Row 8: the store writes the three deny files, directories `0750` and files `0640`, keeps an existing deny file, and refuses a path that could lift a deny file (a dot file, `web.config`, `index.php`, `..`, NUL) | tests/Filesystem/WpPrivateFilesystemTest::denyFilesAndModesAreWritten, ::anExistingDenyFileIsKept, ::aPathThatCouldLiftTheDenyFilesIsRefused | coded |
| Row 8: a name with an extension a web server may run (`php` and its variants, `phar`, `cgi`, `shtml`, `asp`, `aspx`), in any position of a segment, is refused, so a server without the deny rule has no script to run | tests/Filesystem/WpPrivateFilesystemTest::aNameAWebServerWouldRunIsRefused | coded |
| Row 8: a name with an extension a browser may render as a page of the site (`html`, `htm`, `xhtml`, `xht`, `svg`, `svgz`, `xml`, `xsl`), in any position of a segment, is refused | tests/Filesystem/WpPrivateFilesystemTest::aNameABrowserWouldRenderAsAPageIsRefused | coded |
| Row 8: a segment that ends with a space or a dot or holds a colon, which Windows would trim or read as a stream into another name (`a.php `, `a.php::$DATA`), is refused | tests/Filesystem/WpPrivateFilesystemTest::aNameWindowsWouldTrimIntoAnotherExtensionIsRefused | coded |
| Row 8: the default directory ends with a random segment drawn once per site and stored in a non-autoloaded option, a stored value of another shape is never used, and the area directory holds the deny files | tests/Filesystem/WpPrivateFilesystemTest::theDefaultIsUnderUploadsAndTheOptionOverridesIt, ::theDefaultSegmentIsStoredOnceAndDiffersBetweenSites | coded |
| Row 8: a symbolic link as the store, as a file or as a directory of it, or as a deny file is refused and nothing outside the store is read or written | tests/Filesystem/WpPrivateFilesystemTest::aSymlinkIsRefused | coded |
| Row 8: a store open to others or writable by the group, a file the group or others can write, and a directory or file another user owns are refused; the store is never in a plugin or temporary directory nor configured with `..`; the default is under uploads and the option overrides it | tests/Filesystem/WpPrivateFilesystemTest::aDirectoryOpenToOthersOrWritableByTheGroupIsRefused, ::aDirectoryOrFileOfAnotherUserIsRefused, ::neverInThePluginOrATemporaryDirectory, ::theDefaultIsUnderUploadsAndTheOptionOverridesIt | coded |
| Row 9: user context kit | tests/Conformance/WpUserContextConformanceTest::createResolver | planned |
| Row 9: the id is an int for a logged-in user and null otherwise | tests/Bus/WpUserContextTest::returnsNullWhenNoUserIsLoggedIn | coded |
| Row 10: the access kit against the kernel container | tests/Conformance/WpKernelAccessConformanceTest::theKitRunsAgainstTheKernelContainer | coded |
| Row 10: the access kit with REST requests | tests/Conformance/WpRestAccessConformanceTest::theKitRunsWithRestRequests | coded |
| Row 10: the access kit on a real WordPress, with real users, capabilities and nonces, for admin and REST requests | tests/Integration/Conformance/WpKernelAccessOnWordPressTest::theKitRunsOnARealWordPress, tests/Integration/Conformance/WpRestAccessOnWordPressTest::theKitRunsWithRealRestRequests | coded |
| Row 10: the permission callback and the kernel's listener give the same outcome (shown on the stubs; each decider runs on a real WordPress in the row above and in WP-008's `RestAccessMatrixTest`) | tests/Conformance/WpRestPermissionCallbackAgreesWithTheGateTest::everyKitScenarioGivesTheSameOutcome | coded |
| Row 10: the capability map is a bijection onto the plugin's own capabilities and refuses a core capability | tests/Security/WpCapabilityMapTest::aMapIsABijectionOntoTheOwnCapabilities | planned |
| Row 10: an unmapped key is denied | tests/Security/WpCapabilityCheckerTest::anUnmappedKeyIsDenied | coded |
| Row 10: `check()` is true only for a real logged-in user | tests/Http/Auth/WpAuthenticatorTest::checkIsTrueOnlyForARealUser | coded |
| Row 11: CSRF verifier kit, `honoursTokenId()` true | tests/Security/WpNonceVerifierConformanceTest::honoursTokenId | coded |
| Row 11: on REST the verified action is `wp_rest`; on a page it is built from the component and the token id | tests/Security/WpNonceVerifierTest::theActionIsWpRestOnRest, tests/Security/WpNonceVerifierTest::theActionIsTheComponentAndTheTokenIdOnPages | planned |
| Row 11: an application-password request is stateless and skips CSRF, a login cookie with an `Authorization` header does not | tests/Security/RestNonceTest::anApplicationPasswordRequestIsStateless, tests/Security/RestNonceTest::aLoginCookieWithAnAuthorizationHeaderNeedsTheNonce | coded |
| Row 12: response emitter kit over a child web server | tests/Conformance/WpResponseEmitterConformanceTest::hostBootstrapFile | planned |
| Row 13: mail transport kit, accepted recipients are To, Cc and Bcc | tests/Mail/WpMailTransportConformanceTest::createTransport | coded |
| Row 14: translator kit | tests/Translation/WpTranslatorConformanceTest::createTranslator | coded |
| Row 15: cache adapter kit on both backends, `persistsAcrossInstances()` true, and on the transient backend of a real WordPress | tests/Cache/WpObjectCacheAdapterConformanceTest::createAdapter, tests/Cache/WpTransientCacheAdapterConformanceTest::createAdapter, tests/Integration/Cache/WpTransientCacheAdapterOnWordPressTest::createAdapter | coded |
| Row 15: an empty group throws and there is no default group | tests/Cache/WpObjectCacheAdapterConstructionTest::requiresAGroupAndIsBoundByTheConsumer | coded |
| Row 16: HTTP decorator kit through the DNS seam (the guard is proved again on a real WordPress, WP-012) | tests/Http/Client/WpHttpClientDecoratorConformanceTest::createDecoratedClient | coded |
| Row 17: host events are native WordPress actions | tests/Bus/WpHostEventBridgeTest::dispatchBroadcastsANativePrefixedAction | coded |
| Row 18: conditions compile to named placeholders | tests/Persistence/Query/WpdbConditionCompilerTest::equalityEmitsANamedPlaceholder | coded |
| Row 19: `#[Table]` descriptors are applied through `dbDelta()` | tests/Database/Schema/WpDbDeltaSchemaBuilderAdapterTest::appliesAdditivelyAndRefusesAlteration | coded |
| Row 20: host session storage kit | tests/Integration/Http/Session/WpSessionStorageConformanceTest, tests/Integration/Http/Session/WpAnonymousSessionStorageConformanceTest (the kit's final methods, on a real WordPress) | coded |
| Row 21: the atomic boundary rolls back and rethrows | tests/Database/WpTransactionManagerTest::executeAtomicRollsBackAndRethrows, tests/Integration/Database/WpTransactionManagerIntegrationTest::aFailedBoundaryLeavesNoRowAndANestedOneOnlyItsOwn | coded |
| Row 21: the graceful boundary returns the failure at depth 0 and rethrows when nested | tests/Database/WpTransactionManagerTest::executeGracefulReturnsAtDepthZeroAndRethrowsWhenNested | coded |
| Row 21: a graceful operation that returns a `Throwable` is refused with a rollback, returned at depth 0 and rethrown when nested | tests/Database/WpTransactionManagerTest::executeGracefulRefusesAnOperationThatReturnsAThrowable | coded |
| Row 21, on MySQL and MariaDB: a failed nested boundary undoes only its own row and the outer boundary that catches it commits; an outer failure after a nested success leaves no row | tests/Integration/Database/WpTransactionManagerIntegrationTest::anInnerFailureIsUndoneAloneAndTheOuterBoundaryDecides, ::anOuterFailureAfterASuccessfulInnerRollsBackBoth | coded |
| Row 21, on MySQL and MariaDB: a transaction the server ended inside a nested boundary (DDL sent straight through `$wpdb`) fails the nested rollback and the outer commit, no nested boundary opens in it, and the rows the DDL and the autocommit left are counted | tests/Integration/Database/WpTransactionManagerIntegrationTest::aTransactionEndedByTheServerIsNeverReportedAsCommitted, tests/Database/WpdbConnectionAdapterTest::aTransactionEndedByTheServerFailsTheNestedAndTheOuterBoundary | coded |
| Row 21, on MySQL and MariaDB: two products booted in one request share the transaction of the connection; the second product's boundary inside the first's is a savepoint, so its failure leaves the first product's rows uncommitted until the outer commit, and an outer failure after its success leaves no row | tests/Database/WpdbSharedTransactionStateTest::aBoundaryOfAnotherAdapterOnTheSameConnectionIsASavepoint, tests/Integration/Database/TwoProductsOneTransactionTest::theOtherProductFailsAndTheFirstCommitsOnlyItsOwnRows, ::theFirstProductFailsAfterTheOtherSucceededAndNothingStays | coded |
| Row 21, on MySQL and MariaDB: a session the server dropped (`KILL`) inside a boundary is never reported as committed | tests/Database/WpdbReconnectInTransactionTest::aCommitOnANewSessionIsNeverReportedAsCommitted, tests/Integration/Database/WpTransactionManagerIntegrationTest::aSessionTheServerDroppedIsNeverReportedAsCommitted | coded |
| Row 21: a failed boundary whose session check fails (a read/write-splitting drop-in that read from a replica, a write refused after it, a session the drop-in cannot name) still rolls back the whole transaction on the primary, at depth 0 and nested, and a failed `ROLLBACK` is not sent again | tests/Database/WpdbSplitDropInRollbackTest::aFailedOutermostBoundaryRollsBackThePrimaryAfterAReplicaRead, ::aWriteRefusedAfterAReplicaReadRollsBackThePrimary, ::aFailedNestedBoundaryRollsBackTheWholeTransactionOnThePrimary, ::aSessionTheDropInCannotNameRollsBackThePrimary, ::theNextBoundaryStartsAfterTheRollbackOnThePrimary, ::aRollbackThatFailedIsNotSentAgain | coded |
| Row 21, on MySQL and MariaDB: DDL through the adapter is refused inside a boundary, and no write runs once the transaction is ended | tests/Database/WpdbWriteInEndedTransactionTest::ddlIsRefusedInsideABoundary, ::noWriteRunsAfterTheServerEndedTheTransaction, tests/Integration/Database/WpTransactionManagerIntegrationTest::ddlThroughTheAdapterIsRefusedInsideABoundary | coded |
| Row 21, on MySQL and MariaDB: a deadlock the work caught ends the transaction; a lock wait timeout does only when `innodb_rollback_on_timeout` is ON | tests/Database/WpdbDeadlockInTransactionTest::aDeadlockTheWorkCaughtEndsTheTransaction, ::aLockWaitTimeoutRollsBackOnlyTheStatementByDefault, tests/Integration/Database/WpTransactionManagerIntegrationTest::aDeadlockTheWorkCaughtIsNeverReportedAsCommitted | coded |
| Row 21, on MySQL and MariaDB: the outermost boundary holds a savepoint it releases before the `COMMIT`, so a deadlock or DDL sent straight through `$wpdb` with no nested boundary is never reported as committed | tests/Database/WpdbConnectionAdapterTest::theOutermostBoundaryHoldsASavepointItReleasesBeforeTheCommit, ::aTransactionEndedByTheServerWithNoNestedBoundaryIsNeverReportedAsCommitted, tests/Integration/Database/WpTransactionManagerIntegrationTest::aDeadlockSentStraightThroughWpdbWithNoNestedBoundaryIsNeverReportedAsCommitted, ::ddlSentStraightThroughWpdbWithNoNestedBoundaryIsNeverReportedAsCommitted | coded |
| Row 21, on MySQL and MariaDB: a statement that ends the open transaction or may end it (transaction control, a quoted `autocommit`, an implicit commit, a compound statement, `CALL`, `EXECUTE`) is refused by `execute()` inside a boundary; a full lock table ends the transaction | tests/Database/WpdbWriteInEndedTransactionTest::aStatementThatEndsTheTransactionIsRefusedInsideABoundary, ::aStatementThatDoesNotEndTheTransactionRunsInsideABoundary, tests/Database/WpdbDeadlockInTransactionTest::aFullLockTableTheWorkCaughtEndsTheTransaction, tests/Integration/Database/WpTransactionManagerIntegrationTest::aStatementThatEndsTheTransactionIsRefusedThroughTheAdapterInsideABoundary | coded |
| Row 21, on MySQL and MariaDB: a write to a MyISAM table stays after the rollback, at depth 0 and to a savepoint | tests/Integration/Database/WpTransactionManagerIntegrationTest::aRollbackDoesNotUndoAWriteToATableWithoutTransactions | coded |
| Row 22: the native component is the plugin slug | tests/Runtime/WpComponentNameResolverTest::returnsThePluginSlug | planned |
| Row 23: a facade on the default slot is refused | tests/Runtime/Facade/FacadeSlotBootTest::aProductOnTheDefaultFacadeSlotIsRefusedAtBoot (WP-011) | coded |
| Row 23: `getDefinitions()` returns each class once keyed by its short name and refuses two classes with one short name | tests/Runtime/WpFacadeLoaderTest::everyClassIsReturnedOnceByShortNameWithTheHookFacadeLast, ::twoFacadesWithOneShortNameAreRefusedNamingBoth | coded |
| Rows 24 to 27: `configure()` binds none of these class C defaults | tests/Runtime/WpBootstrapTest::leavesClassCDefaultsToFrameworkDefaults | coded |
| Rows 9 and 26: in the compiled container of a product, `UserContextResolverInterface` resolves to `WpUserContext`, never the framework's null resolver, and `ErrorReporterInterface` to the framework's `NullErrorReporter` | tests/Runtime/WpBootstrapTest::theWordPressUserContextWinsOverTheFrameworkNullDefault, tests/Runtime/Composition/HostBindingsCompositionTest::theUserContextIsTheWordPressOneNotTheNullDefault, ::theErrorReporterIsTheFrameworkDefaultOfAClassCPort | coded |
| Rows 29 and 30: actor and origin values for each entry kind | tests/Logging/WpActorResolverTest::valuesByEntry, tests/Logging/WpOriginResolverTest::valuesByEntry | planned |
| Row 31: the logger writes one line through the error log and creates no file | tests/Logging/WpErrorLogLoggerTest::createsNoFileAndRaisesNoError | coded |
| Row 28: WordPress keys reach the inner logger redacted | tests/Logging/WpSecretRedactionTest::wordpressKeysAreRedacted | planned |
| Row 32: the renderer is the container's `ExceptionRendererInterface` | tests/Http/WpExceptionRendererTest::isBoundAsTheFrameworkRenderer | planned |
| Row 33: host receiver kit | tests/Bus/WpHostReceiverConformanceTest::createReceiver | planned |
| Row 33: host task failure semantics kit | tests/Bus/WpHostTaskFailureSemanticsTest::runTask | planned |
| Row 34: the plan refuses what Action Scheduler cannot express | tests/Bus/WpRecurringProjectionTest::refusesSixFieldsHashedAndUnknownMacros, tests/Bus/WpMessengerHooksTest::bootAssertsForACronDeclaration | planned |
| Row 35: router common surface kit | tests/Conformance/WpRouterSignatureConformanceTest::createRouter | coded |
| Row 36: no second authentication contract and no WordPress object outside the authenticator | tests/Http/Auth/WpAuthenticatorTest::implementsTheFrameworkInterface, tests/Architecture/NoParallelAuthenticationTest::noRequestAuthenticatorNoWpHttpKernelNoNonceAttributeNoCsrfGuard | coded |
| Rows 37, 39 to 41: class D ends keep their own tests | tests/Security/CapabilityRegistrarTest::registerGrantsEveryDeclaredCapabilityPerRole, tests/Settings/FieldRendererTest, tests/Privacy/PrivacyRegistrarTest::registeredExporterFilterDispatchesToTheProviderEndToEnd | coded |
| Row 38: the schema upgrade runs once under a lock, keeps the version on failure, builds physical names per site and checks the schema against the domain | tests/Database/Schema/WpSchemaUpgraderTest::runsOnceUnderALockAndKeepsVersionOnFailure, tests/Database/Schema/WpMigrationRunnerTest::installsAndUpgradesThroughTheAdapter, tests/Database/WpTableNamesTest::buildsPhysicalNamesAndFollowsSwitchToBlog, tests/Integration/Database/Schema/Conformance/FixtureDomainSchemaTest | coded |
| Row 42: the version notice is the WordPress channel of the guard | tests/Runtime/WpLibraryVersionNoticeTest::aNonAdministratorNeverSeesTheNotice (WP-011) | coded |
| Row 43: no host CSRF attribute exists | tests/Architecture/NoParallelAuthenticationTest::noRequestAuthenticatorNoWpHttpKernelNoNonceAttributeNoCsrfGuard (WP-004) | coded |
| Row 44: the base kernel implements `HostKernelInterface` and keeps one instance per product class | tests/Runtime/KernelSignatureTest::theBaseImplementsTheStaticContract, tests/Runtime/KernelSlotPerProductTest::twoProductKernelsKeepTheirOwnInstance (WP-011) | coded |
| Row 45: the build loads module rows of a plugin directory through the framework loader | tests/Runtime/Composition/BuildOrderTest::theStepsRunInTheDocumentedOrder | coded |
| Row 46: no class implements `ServiceLoaderInterface` and no registrar scans a directory | tests/Architecture/NoSecondDiscoveryTest::noClassImplementsServiceLoaderInterface | planned |
| Rule 6: the package's static points are the closed list of WP-011 | tests/Architecture/WpStaticSurfaceListTest::theStaticPointsAreTheClosedList (WP-011) | coded |
| Rule 6: two plugins in one request each resolve their own container | tests/Runtime/TwoPluginsOneRequestTest::eachPluginResolvesItsOwnContainer (WP-011) | coded |
| Rule 6: a nonce of one plugin is refused by the other for the same user | tests/Security/WpNonceVerifierTest::aNonceOfAnotherPluginIsRefused | coded |
| Rule 6: session keys do not cross-read | tests/Integration/Runtime/TwoPluginsOneRequestTest::sessionsOfTwoPluginsDoNotMix, ::eachPluginHasItsOwnAnonymousCookie, ::flashOfOneProductIsNotConsumedByTheOther (WP-011) | coded |
| Rule 6: cache groups and text domains do not cross-read | tests/Runtime/TwoProductsInfrastructureTest::eachProductReadsOnlyItsOwnValues, tests/Runtime/TwoPluginsOneRequestTest::eachPluginKeepsItsTextDomainAndCacheGroup | coded |
| Rule 6: capability maps and facade slots do not cross-read | tests/Runtime/TwoPluginsOneRequestTest::eachProductDecidesWithItsOwnMapAndNonce, ::facadeSlotsDoNotCrossRead (WP-011) | coded |
| Rule 7: `configure()` binds every port of classes A to C by interface id, all private except host entries | tests/Runtime/WpBootstrapTest::bindsEveryPort, tests/Runtime/HostVisibilityTest::everythingIsPrivateByDefault (WP-011) | coded |
| Rule 7: `configure()` binds `cache.app` over the group option and the translator over the text-domain option, the component name when null | tests/Runtime/WpBootstrapInfrastructureBindingsTest::bindsTheHostPiecesAndTheCacheOverTheGroupOption | coded |
| Rule 7: no `wordpress.*` synthetic service and no binding reads a WordPress global | tests/Runtime/ContainerDumpHoldsNoConfigTest::onlyTheKernelIsSynthetic, ::noDefinitionArgumentHoldsAWordPressValue (WP-011) | coded |
| Rule 7: `WpBootstrap` has no static member and implements `BootstrapInterface` | tests/Runtime/WpBootstrapTest::implementsBootstrapInterfaceWithNoStaticMember (WP-011) | coded |
| Rule 8: `WpBootstrap` passes the framework bootstrap kit | tests/Runtime/WpBootstrapConformanceTest | coded |
| Rule 10: the class C defaults stay bound | tests/Runtime/WpBootstrapTest::leavesClassCDefaultsToFrameworkDefaults | coded |
| Rule 11: the matrix of `API-STABILITY.md` equals the table | tests/Tooling/PortMatrixTest::theApiStabilityMatrixEqualsTheTable | planned |
| Rule 9: no WordPress interface duplicates a framework port. Moved out of the ports change of WP-012: it closes only when `Http\Contract\ResponseEmitterInterface` (row 12, WP-007) and `Cron\Contract\JobSchedulerInterface` (WP-010) leave, so it goes with the messaging change, and the interfaces that stay (`AdminPageFallbackInterface`, `RestControllerInterface`) are added to the list of rule 9 there | tests/Architecture/NoParallelPortTest::noWordPressInterfaceDuplicatesAFrameworkPort | planned |

## Consumer impact

- **WordPress products (plugins built on this package):**
  - declare their product kernel over `WpKernel` and pass their values in `WpProductOptions` (WP-011), and stop binding the host concretes one by one;
  - pass a cache group of their own and a `WpCapabilityMap` of their own capabilities in `WpProductOptions`;
  - stop using `RequestAuthenticatorInterface`, the own `ResponseEmitterInterface`, `WpMailer`, `HttpClient`, `CacheSupportPsr16` and the own translator contract: each has a Symfony contract or a framework port in the table, with the owner record that names the replacement;
  - replace `WpUploadsFilesystem` with the `FilesystemInterface` the container binds, the protected store (row 8): the files move from `<uploads>/<component>` to `<uploads>/middaglib-private/<plugin slug>-<segment>` (a random segment the site draws once) or to the product's `privateDirectory`, a file is no longer served by its URL, and a path with a dot segment, `web.config` or `index.php`, or with a script extension (`php`, `phtml`, `phar`, `cgi`, `shtml`, `asp` and their kin) or a page extension (`html`, `htm`, `xhtml`, `xht`, `svg`, `svgz`, `xml`, `xsl`) in any position of a name, is refused; the store encrypts nothing and adds no MAC, so a product encrypts a secret itself; a product that served uploads publicly through the port keeps those files in the media library instead;
  - read `@experimental` as a promise with a limit for `WpTransactionManager`, `WpComponentNameResolver`, `WpFacadeLoader` and `WpKernel`;
  - run the conformance subclasses that the boilerplate ships when they replace a port end with their own.
- **WordPress boilerplate:**
  - ships the product kernel with its `WpProductOptions`;
  - ships `tests/Conformance/` with the subclasses it needs for an end that it replaces, and the documented Action Scheduler requirement for cron expressions.
- **Demo's WordPress shell:**
  - uses the same ends through `configure()` and runs the shared `domain/` code, which type-hints the framework ports and Symfony contracts only;
  - shows the refusals that each end gives (a `cid:` mail part, a private destination, a capability that the map does not name).
