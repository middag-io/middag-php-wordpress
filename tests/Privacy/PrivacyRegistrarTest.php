<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Privacy;

use LogicException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\WordPress\Privacy\Contract\PersonalDataProviderInterface;
use Middag\WordPress\Privacy\PrivacyRegistrar;
use Middag\WordPress\Tests\Http\Routing\FrontEntryTestCase;
use Middag\WordPress\Tests\Runtime\Fixture\FrontKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use stdClass;
use WP_Error;

/**
 * The registrar wires the providers into WordPress's privacy filters, and
 * each exporter and eraser is a user callback (WP-008, rule 24): it runs
 * the provider only when the gate grants the provider's `export` or `erase`
 * action. The registrar and its gate are the ones the plugin's compiled
 * container holds.
 *
 * @internal
 */
#[CoversClass(PrivacyRegistrar::class)]
final class PrivacyRegistrarTest extends FrontEntryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__wp_test_privacy_policy_content'] = [];
        $this->boot();
        $GLOBALS['__wp_test_filters'] = [];
        $this->logIn('orders.view');
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['SCRIPT_NAME'] = '/wp-admin/admin-ajax.php';
        $_SERVER['REQUEST_URI'] = '/wp-admin/admin-ajax.php';
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_privacy_policy_content']);
        parent::tearDown();
    }

    #[Test]
    public function anExporterFailsVisiblyOnRefusal(): void
    {
        $provider = $this->makeProvider('mine', 'Mine');
        $registrar = $this->privacy();
        $registrar->addProvider($provider);

        $export = $registrar->collectExporters([])['mine']['callback'];

        // WordPress sends a WP_Error as the error of the export request
        // (wp_ajax_wp_privacy_export_personal_data()); an empty page would
        // be taken as a complete export without the provider's data.
        $this->logOut();
        $result = $export('jane@example.com', 1);
        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('forbidden', $result->get_error_code());

        // Logged in without the plugin capability, with WordPress's own
        // privacy capabilities.
        $this->logIn();
        $GLOBALS['__wp_test_caps'] = ['export_others_personal_data' => true, 'manage_options' => true];
        $result = $export('jane@example.com', 1);
        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('forbidden', $result->get_error_code());
        self::assertNull($provider->lastCall, 'the provider never ran');

        $this->logIn('orders.view');
        self::assertSame(['data' => [['group_id' => 'mine']], 'done' => false], $export('jane@example.com', 1));
        self::assertSame(['export', 'jane@example.com', 1], $provider->lastCall);
    }

    #[Test]
    public function anEraserFailsClosedOnRefusal(): void
    {
        $provider = $this->makeProvider('mine', 'Mine');
        $registrar = $this->privacy();
        $registrar->addProvider($provider);

        $erase = $registrar->collectErasers([])['mine']['callback'];

        // WordPress sends a WP_Error as the error of the erasure request
        // (wp_ajax_wp_privacy_erase_personal_data()): nothing is removed and
        // no page is reported done.
        $this->logOut();
        $result = $erase('jane@example.com', 1);
        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('forbidden', $result->get_error_code());

        // Logged in without the plugin capability, with WordPress's own
        // privacy capabilities.
        $this->logIn();
        $GLOBALS['__wp_test_caps'] = ['erase_others_personal_data' => true, 'delete_users' => true, 'manage_options' => true];
        $result = $erase('jane@example.com', 1);
        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('forbidden', $result->get_error_code());
        self::assertNull($provider->lastCall, 'the provider never ran');

        $this->logIn('orders.view');
        self::assertSame(['items_removed' => true, 'items_retained' => false, 'messages' => [], 'done' => true], $erase('jane@example.com', 1));
        self::assertSame(['erase', 'jane@example.com', 1], $provider->lastCall);
    }

    #[Test]
    public function aProviderActionWithoutACapabilityIsRefused(): void
    {
        $registrar = $this->privacy();
        $registrar->addProvider(new class implements PersonalDataProviderInterface {
            public bool $ran = false;

            public function key(): string
            {
                return 'login-only';
            }

            public function label(): string
            {
                return 'Login only';
            }

            #[Auth]
            public function export(string $email, int $page): array
            {
                $this->ran = true;

                return ['data' => [], 'done' => true];
            }

            public function erase(string $email, int $page): array
            {
                $this->ran = true;

                return ['items_removed' => true, 'items_retained' => false, 'messages' => [], 'done' => true];
            }
        });

        foreach (['collectExporters', 'collectErasers'] as $collect) {
            $callback = $registrar->{$collect}([])['login-only']['callback'];

            try {
                $callback('jane@example.com', 1);
                self::fail($collect . ' ran an action that declares no capability');
            } catch (LogicException $logicException) {
                self::assertStringContainsString('declares no capability', $logicException->getMessage());
            }
        }
    }

    #[Test]
    public function registerHooksBothPrivacyFilters(): void
    {
        $registrar = $this->privacy();
        $registrar->register();

        self::assertArrayHasKey('wp_privacy_personal_data_exporters', $GLOBALS['__wp_test_filters']);
        self::assertArrayHasKey('wp_privacy_personal_data_erasers', $GLOBALS['__wp_test_filters']);
    }

    #[Test]
    public function registeredExporterFilterDispatchesToTheProviderEndToEnd(): void
    {
        $provider = $this->makeProvider('my-plugin-orders', 'My Plugin Orders');
        $registrar = $this->privacy();
        $registrar->addProvider($provider);
        $registrar->register();

        // Pull the exact callback WordPress would have hooked, then dispatch it
        // the way WP does — this proves register() wired the RIGHT callable, not
        // just that collectExporters() works in isolation.
        $filter = $this->hookedFilter('wp_privacy_personal_data_exporters');
        $exporters = $filter([]);

        self::assertArrayHasKey('my-plugin-orders', $exporters);
        self::assertSame('My Plugin Orders', $exporters['my-plugin-orders']['exporter_friendly_name']);

        // WordPress then calls the per-provider callback with the email + page.
        $result = ($exporters['my-plugin-orders']['callback'])('jane@example.com', 2);

        self::assertSame(['export', 'jane@example.com', 2], $provider->lastCall);
        self::assertFalse($result['done']);
        self::assertSame([['group_id' => 'my-plugin-orders']], $result['data']);
    }

    #[Test]
    public function registeredEraserFilterDispatchesToTheProviderEndToEnd(): void
    {
        $provider = $this->makeProvider('my-plugin-orders', 'My Plugin Orders');
        $registrar = $this->privacy();
        $registrar->addProvider($provider);
        $registrar->register();

        $filter = $this->hookedFilter('wp_privacy_personal_data_erasers');
        $erasers = $filter([]);

        self::assertArrayHasKey('my-plugin-orders', $erasers);
        self::assertSame('My Plugin Orders', $erasers['my-plugin-orders']['eraser_friendly_name']);

        $result = ($erasers['my-plugin-orders']['callback'])('jane@example.com', 1);

        self::assertSame(['erase', 'jane@example.com', 1], $provider->lastCall);
        self::assertTrue($result['items_removed']);
        self::assertTrue($result['done']);
    }

    #[Test]
    public function registeredFilterIsSafeWithNoProviders(): void
    {
        $registrar = $this->privacy();
        $registrar->register();

        // No providers: the hooked callback returns the running registry
        // unchanged (other plugins' entries preserved, nothing of ours added).
        $filter = $this->hookedFilter('wp_privacy_personal_data_exporters');
        $existing = ['core' => ['exporter_friendly_name' => 'Core', 'callback' => static fn (): array => []]];

        self::assertSame($existing, $filter($existing));
    }

    #[Test]
    public function collectorsPreserveExistingEntriesFromOtherPlugins(): void
    {
        $registrar = $this->privacy();
        $registrar->addProvider($this->makeProvider('mine', 'Mine'));

        $exporters = $registrar->collectExporters(['core' => ['exporter_friendly_name' => 'Core', 'callback' => static fn (): array => []]]);

        self::assertArrayHasKey('core', $exporters);
        self::assertArrayHasKey('mine', $exporters);
    }

    #[Test]
    public function addProviderIsKeyedSoLaterRegistrationWins(): void
    {
        $registrar = $this->privacy();
        $registrar->addProvider($this->makeProvider('same', 'First'));
        $registrar->addProvider($this->makeProvider('same', 'Second'));

        self::assertSame(['same'], $registrar->getRegisteredKeys());

        $exporters = $registrar->collectExporters([]);
        self::assertSame('Second', $exporters['same']['exporter_friendly_name']);
    }

    #[Test]
    public function aProviderFactoryRunsOnceAndOnlyInsideThePrivacyFilters(): void
    {
        $provider = $this->makeProvider('lazy-orders', 'Lazy Orders');
        $built = 0;
        $registrar = $this->privacy();
        $registrar->addProviderFactory(static function () use ($provider, &$built): PersonalDataProviderInterface {
            ++$built;

            return $provider;
        });
        $registrar->register();

        self::assertSame(0, $built, 'neither the registration nor register() builds the provider');

        $exporters = $this->hookedFilter('wp_privacy_personal_data_exporters')([]);
        $erasers = $this->hookedFilter('wp_privacy_personal_data_erasers')([]);

        self::assertSame(1, $built, 'built once for both filters');
        self::assertSame('Lazy Orders', $exporters['lazy-orders']['exporter_friendly_name']);
        self::assertSame('Lazy Orders', $erasers['lazy-orders']['eraser_friendly_name']);

        $result = ($exporters['lazy-orders']['callback'])('jane@example.com', 1);
        self::assertSame(['export', 'jane@example.com', 1], $provider->lastCall);
        self::assertSame([['group_id' => 'lazy-orders']], $result['data']);
    }

    #[Test]
    public function theGateAppliesToAProviderFromAFactory(): void
    {
        $provider = $this->makeProvider('lazy-orders', 'Lazy Orders');
        $registrar = $this->privacy();
        $registrar->addProviderFactory(static fn (): PersonalDataProviderInterface => $provider);
        $this->logOut();

        $exporters = $registrar->collectExporters([]);
        $result = ($exporters['lazy-orders']['callback'])('jane@example.com', 1);

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertNull($provider->lastCall);
    }

    #[Test]
    public function aFactoryRegisteredLaterUnderTheSameKeyWins(): void
    {
        $registrar = $this->privacy();
        $registrar->addProvider($this->makeProvider('same', 'Eager'));
        $registrar->addProviderFactory(fn (): PersonalDataProviderInterface => $this->makeProvider('same', 'Lazy'));

        self::assertSame('Lazy', $registrar->collectExporters([])['same']['exporter_friendly_name']);
        self::assertSame(['same'], $registrar->getRegisteredKeys());
    }

    #[Test]
    public function aFactoryThatReturnsNoProviderIsRefused(): void
    {
        $registrar = $this->privacy();
        $registrar->addProviderFactory(static fn (): object => new stdClass());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('stdClass');
        $registrar->collectExporters([]);
    }

    #[Test]
    public function addPrivacyPolicyContentDelegatesThroughTheSeam(): void
    {
        $registrar = $this->privacy();
        $registrar->addPrivacyPolicyContent('My Plugin', '<p>policy</p>');

        $recorded = $GLOBALS['__wp_test_privacy_policy_content'][0] ?? null;
        self::assertNotNull($recorded);
        self::assertSame('My Plugin', $recorded['plugin_name']);
    }

    private function privacy(): PrivacyRegistrar
    {
        $registrar = FrontKernel::get(PrivacyRegistrar::class);
        self::assertInstanceOf(PrivacyRegistrar::class, $registrar);

        return $registrar;
    }

    private function logOut(): void
    {
        $GLOBALS['__wp_test_logged_in'] = false;
        $GLOBALS['__wp_test_user_id'] = 0;
        $GLOBALS['__wp_test_caps'] = [];
    }

    /**
     * The callback the registrar hooked onto a WordPress filter (as recorded by
     * the add_filter stub).
     */
    private function hookedFilter(string $hook): callable
    {
        $entry = $GLOBALS['__wp_test_filters'][$hook][0] ?? null;
        self::assertIsArray($entry, sprintf('no callback hooked onto %s', $hook));

        /** @var callable $callback */
        $callback = $entry['callback'];

        return $callback;
    }

    /**
     * A spy provider that records its last call and returns canned WP shapes;
     * its actions declare the fixture's capability key.
     */
    private function makeProvider(string $key, string $label): PersonalDataProviderInterface
    {
        return new class($key, $label) implements PersonalDataProviderInterface {
            /** @var null|array{0: string, 1: string, 2: int} */
            public ?array $lastCall = null;

            public function __construct(private readonly string $key, private readonly string $label) {}

            public function key(): string
            {
                return $this->key;
            }

            public function label(): string
            {
                return $this->label;
            }

            #[Auth(capabilities: ['orders.view'])]
            public function export(string $email, int $page): array
            {
                $this->lastCall = ['export', $email, $page];

                return ['data' => [['group_id' => $this->key]], 'done' => false];
            }

            #[Auth(capabilities: ['orders.view'])]
            public function erase(string $email, int $page): array
            {
                $this->lastCall = ['erase', $email, $page];

                return ['items_removed' => true, 'items_retained' => false, 'messages' => [], 'done' => true];
            }
        };
    }
}
