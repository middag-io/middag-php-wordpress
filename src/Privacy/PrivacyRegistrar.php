<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Privacy;

use Closure;
use InvalidArgumentException;
use LogicException;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Privacy\Contract\PersonalDataProviderInterface;
use Middag\WordPress\Security\WpCallbackGate;
use Middag\WordPress\Support\PrivacySupport;
use Psr\Log\LoggerInterface;
use Throwable;
use WP_Error;

/**
 * Wires host-supplied {@see PersonalDataProviderInterface} providers into the
 * WordPress personal-data export and erasure flows.
 *
 * The registrar is the only place that touches the WordPress privacy filters
 * (through {@see PrivacySupport}). It contributes one exporter entry and one
 * eraser entry per registered provider; when WordPress dispatches a request for
 * a given email + page it routes the call back to the owning provider. The
 * provider logic stays fully pluggable and OSS-clean — plugin packages
 * register against the contract without importing anything beyond this contract.
 *
 * An exporter and an eraser are user callbacks (WP-008, rule 24): the
 * provider's `export()` and `erase()` are the named domain actions, each with
 * its own `#[Auth(capabilities: [...])]`, and the registrar asks
 * {@see WpCallbackGate::isGranted()} before it calls them. WordPress already
 * checks its own privacy capability and nonce before it calls the callback;
 * the gate adds the plugin's capability. On a refusal the exporter and the
 * eraser return a `WP_Error`, which WordPress sends as the error of the
 * request: the export fails visibly instead of looking complete without the
 * provider's data, and the eraser removes nothing and never reports a page
 * done. A provider method without
 * a capability is the gate's `LogicException` at every call.
 *
 * A place that a module declares with the framework's
 * {@see PersonalDataPlaceInterface} has an exporter and an eraser with no code in
 * the plugin: the kernel calls {@see register()} when there is one. It has no
 * action of the plugin, so the capability is the one of WordPress for its
 * privacy tool, asked again here.
 *
 * @api
 */
final class PrivacyRegistrar
{
    /**
     * By key, in the order the keys were first registered: a provider, a
     * factory not built yet, or the failure of a factory that could not
     * build one. A factory is replaced by what it built, once.
     *
     * @var array<string, Closure|PersonalDataProviderInterface|Throwable>
     */
    private array $entries = [];

    public function __construct(
        private readonly WpCallbackGate $gate,
        private readonly LoggerInterface $logger,
        private readonly ?PersonalDataPlaces $places = null,
        private readonly string $component = '',
    ) {}

    /**
     * Register a provider. Later registrations under the same key win, keeping
     * the WordPress exporter/eraser keyspace unique.
     */
    public function addProvider(PersonalDataProviderInterface $provider): void
    {
        $this->entries[$provider->key()] = $provider;
    }

    /**
     * Register a provider that is built only when WordPress asks for the
     * privacy exporters or erasers, so a request that never opens the privacy
     * tools never builds it: `$registrar->addProviderFactory('acme-orders',
     * static fn () => Kernel::get(OrderPrivacy::class))`.
     *
     * The factory runs at most once per request, the first time a privacy
     * filter asks for `$key`; registering another key later builds nothing
     * else again. When it throws, returns something that is not a provider,
     * or a provider whose `key()` is not `$key`, the failure is logged as
     * `critical` and `$key` gets an exporter and an eraser that return a
     * `WP_Error`: the request fails visibly for this key only, and the
     * factory is not run again in the request. The gate applies to a built
     * provider as to any other. A later registration under the same key
     * wins, whichever method added it.
     *
     * @param Closure(): PersonalDataProviderInterface $factory
     *
     * @throws InvalidArgumentException when the key is empty
     */
    public function addProviderFactory(string $key, Closure $factory): void
    {
        if ($key === '') {
            throw new InvalidArgumentException('A privacy provider factory needs the key of its exporter and eraser.');
        }

        $this->entries[$key] = $factory;
    }

    /**
     * Hook the registered providers onto the WordPress privacy filters.
     *
     * Safe to call when no providers are registered (the filter callbacks then
     * return the running registry unchanged).
     */
    public function register(): void
    {
        PrivacySupport::registerExporters([$this, 'collectExporters']);
        PrivacySupport::registerErasers([$this, 'collectErasers']);
    }

    /**
     * Optionally suggest privacy-policy copy for the site's Privacy Policy
     * Guide. Kept separate from {@see register()} so callers opt in explicitly
     * (it is meant for the `admin_init` hook).
     */
    public function addPrivacyPolicyContent(string $pluginName, string $policyText): void
    {
        PrivacySupport::addPrivacyPolicyContent($pluginName, $policyText);
    }

    /**
     * The keys of all registered providers and factories; no factory is run.
     *
     * @return array<int, string>
     */
    public function getRegisteredKeys(): array
    {
        return array_keys($this->entries);
    }

    /**
     * Filter callback for `wp_privacy_personal_data_exporters`: append one
     * exporter entry per registered provider.
     *
     * The entry's callback runs the provider's export only on a grant of its
     * `export` action and returns a `WP_Error` otherwise, so the export fails
     * visibly instead of completing without the provider's data. A key whose
     * factory failed answers a `WP_Error` too.
     *
     * @param array<string, array{exporter_friendly_name: string, callback: callable}> $exporters
     *
     * @return array<string, array{exporter_friendly_name: string, callback: callable}>
     */
    public function collectExporters(array $exporters): array
    {
        foreach (array_keys($this->entries) as $key) {
            $provider = $this->resolve($key);

            if ($provider instanceof Throwable) {
                $exporters[$key] = [
                    'exporter_friendly_name' => $key,
                    'callback' => static fn (): WP_Error => new WP_Error('provider_unavailable', 'This personal data could not be exported: its provider failed to load.', ['status' => 500]),
                ];

                continue;
            }

            $exporters[$key] = [
                'exporter_friendly_name' => $provider->label(),
                'callback' => fn (string $email, int $page = 1): array|WP_Error => $this->gate->isGranted($provider, 'export', WpSurface::Admin)
                    ? $provider->export($email, $page)
                    : new WP_Error('forbidden', 'Sorry, you are not allowed to export this personal data.', ['status' => 403]),
            ];
        }

        foreach ($this->places?->names() ?? [] as $place) {
            $exporters[$this->component . '-' . $place] = [
                'exporter_friendly_name' => $this->component . ': ' . $place,
                'callback' => fn (string $email, int $page = 1): array|WP_Error => $this->places->export($place, $email, $page),
            ];
        }

        return $exporters;
    }

    /**
     * Filter callback for `wp_privacy_personal_data_erasers`: append one eraser
     * entry per registered provider.
     *
     * The entry's callback runs the provider's erase only on a grant of its
     * `erase` action and returns a `WP_Error` otherwise, so the erasure fails
     * closed instead of reporting a page done. A key whose factory failed
     * answers a `WP_Error` too.
     *
     * @param array<string, array{eraser_friendly_name: string, callback: callable}> $erasers
     *
     * @return array<string, array{eraser_friendly_name: string, callback: callable}>
     */
    public function collectErasers(array $erasers): array
    {
        foreach (array_keys($this->entries) as $key) {
            $provider = $this->resolve($key);

            if ($provider instanceof Throwable) {
                $erasers[$key] = [
                    'eraser_friendly_name' => $key,
                    'callback' => static fn (): WP_Error => new WP_Error('provider_unavailable', 'This personal data could not be erased: its provider failed to load.', ['status' => 500]),
                ];

                continue;
            }

            $erasers[$key] = [
                'eraser_friendly_name' => $provider->label(),
                'callback' => fn (string $email, int $page = 1): array|WP_Error => $this->gate->isGranted($provider, 'erase', WpSurface::Admin)
                    ? $provider->erase($email, $page)
                    : new WP_Error('forbidden', 'Sorry, you are not allowed to erase this personal data.', ['status' => 403]),
            ];
        }

        foreach ($this->places?->names() ?? [] as $place) {
            $erasers[$this->component . '-' . $place] = [
                'eraser_friendly_name' => $this->component . ': ' . $place,
                'callback' => fn (string $email, int $page = 1): array|WP_Error => $this->places->erase($place, $email),
            ];
        }

        return $erasers;
    }

    /**
     * The provider of `$key`, built from its factory the first time, or the
     * failure that kept it from being built.
     */
    private function resolve(string $key): PersonalDataProviderInterface|Throwable
    {
        $entry = $this->entries[$key];

        if (!$entry instanceof Closure) {
            return $entry;
        }

        try {
            $provider = $entry();

            if (!$provider instanceof PersonalDataProviderInterface) {
                throw new LogicException(sprintf('The privacy provider factory of "%s" returned %s, not a %s.', $key, get_debug_type($provider), PersonalDataProviderInterface::class));
            }

            if ($provider->key() !== $key) {
                throw new LogicException(sprintf('The privacy provider factory of "%s" built the provider of "%s".', $key, $provider->key()));
            }

            $resolved = $provider;
        } catch (Throwable $throwable) {
            $this->logger->critical('The privacy provider "{key}" could not be built; its exporter and eraser answer an error: {exception}: {message}', [
                'key' => $key,
                'exception' => $throwable::class,
                'message' => $throwable->getMessage(),
            ]);
            $resolved = $throwable;
        }

        return $this->entries[$key] = $resolved;
    }
}
