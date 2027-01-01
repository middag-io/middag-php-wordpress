<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Privacy;

use InvalidArgumentException;
use LogicException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Privacy\PersonalData;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Privacy\Contract\PersonalDataProviderInterface;
use Middag\WordPress\Privacy\PersonalDataPlaces;
use Middag\WordPress\Privacy\PrivacyRegistrar;
use Middag\WordPress\Security\WpCallbackGate;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use Middag\WordPress\Tests\Http\Routing\FrontEntryTestCase;
use Middag\WordPress\Tests\Privacy\Fixture\LongPlace;
use Middag\WordPress\Tests\Runtime\Fixture\FrontKernel;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use RuntimeException;
use stdClass;
use Symfony\Component\DependencyInjection\ServiceLocator;
use WP_Error;
use WP_User;

/**
 * The registrar wires the providers into WordPress's privacy filters, and
 * each exporter and eraser is a user callback (WP-008, rule 24): it runs
 * the provider only when the gate grants the provider's `export` or `erase`
 * action. The registrar and its gate are the ones the plugin's compiled
 * container holds.
 *
 * @internal
 */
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

        // No providers: the hooked callback keeps the entries of the other plugins
        // and adds only the place of the library, the sessions of the plugin.
        $filter = $this->hookedFilter('wp_privacy_personal_data_exporters');
        $existing = ['core' => ['exporter_friendly_name' => 'Core', 'callback' => static fn (): array => []]];

        $all = $filter($existing);

        self::assertSame($existing['core'], $all['core']);
        self::assertSame(['core', 'front-fixture:middag.sessions'], array_keys($all));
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
        $registrar = new PrivacyRegistrar($this->gate(), new RecordingLogger());
        $registrar->addProviderFactory('lazy-orders', static function () use ($provider, &$built): PersonalDataProviderInterface {
            ++$built;

            return $provider;
        });
        // This registrar's filters are hooked first: the other tests read the
        // first callback of the hook, so the hooks are restored at the end.
        $filters = $GLOBALS['__wp_test_filters'] ?? [];
        unset($GLOBALS['__wp_test_filters']['wp_privacy_personal_data_exporters'], $GLOBALS['__wp_test_filters']['wp_privacy_personal_data_erasers']);
        $registrar->register();

        self::assertSame(['lazy-orders'], $registrar->getRegisteredKeys(), 'the keys are known without building');
        self::assertSame(0, $built, 'neither the registration, register() nor the keys build the provider');

        $exporters = $this->hookedFilter('wp_privacy_personal_data_exporters')([]);
        $erasers = $this->hookedFilter('wp_privacy_personal_data_erasers')([]);

        self::assertSame(1, $built, 'built once for both filters');
        self::assertSame('Lazy Orders', $exporters['lazy-orders']['exporter_friendly_name']);
        self::assertSame('Lazy Orders', $erasers['lazy-orders']['eraser_friendly_name']);

        $result = ($exporters['lazy-orders']['callback'])('jane@example.com', 1);
        $GLOBALS['__wp_test_filters'] = $filters;
        self::assertSame(['export', 'jane@example.com', 1], $provider->lastCall);
        self::assertSame([['group_id' => 'lazy-orders']], $result['data']);
    }

    #[Test]
    public function theGateRefusesTheExporterAndTheEraserOfAProviderFromAFactory(): void
    {
        $provider = $this->makeProvider('lazy-orders', 'Lazy Orders');
        $registrar = new PrivacyRegistrar($this->gate(), new RecordingLogger());
        $registrar->addProviderFactory('lazy-orders', static fn (): PersonalDataProviderInterface => $provider);
        $this->logOut();

        $exported = ($registrar->collectExporters([])['lazy-orders']['callback'])('jane@example.com', 1);
        $erased = ($registrar->collectErasers([])['lazy-orders']['callback'])('jane@example.com', 1);

        self::assertInstanceOf(WP_Error::class, $exported);
        self::assertInstanceOf(WP_Error::class, $erased);
        self::assertSame(403, $erased->get_error_data()['status'] ?? null);
        self::assertNull($provider->lastCall, 'neither export() nor erase() ran');
    }

    #[Test]
    public function aLaterRegistrationUnderTheSameKeyWinsEitherWay(): void
    {
        $registrar = new PrivacyRegistrar($this->gate(), new RecordingLogger());
        $registrar->addProvider($this->makeProvider('same', 'Eager'));
        $registrar->addProviderFactory('same', fn (): PersonalDataProviderInterface => $this->makeProvider('same', 'Lazy'));

        self::assertSame('Lazy', $registrar->collectExporters([])['same']['exporter_friendly_name']);

        $built = 0;
        $inverse = new PrivacyRegistrar($this->gate(), new RecordingLogger());
        $inverse->addProviderFactory('other', function () use (&$built): PersonalDataProviderInterface {
            ++$built;

            return $this->makeProvider('other', 'Lazy');
        });
        $inverse->addProvider($this->makeProvider('other', 'Eager'));

        self::assertSame('Eager', $inverse->collectExporters([])['other']['exporter_friendly_name']);
        self::assertSame(0, $built, 'the replaced factory never runs');
        self::assertSame(['other'], $inverse->getRegisteredKeys());
    }

    #[Test]
    public function aFactoryThatFailsClosesItsKeyOnlyLogsAndDoesNotRunAgain(): void
    {
        $logger = new RecordingLogger();
        $registrar = new PrivacyRegistrar($this->gate(), $logger);
        $calls = 0;
        $registrar->addProviderFactory('broken', static function () use (&$calls): PersonalDataProviderInterface {
            ++$calls;

            throw new RuntimeException('database is gone');
        });
        $registrar->addProvider($this->makeProvider('working', 'Working'));

        $exporters = $registrar->collectExporters([]);
        $erasers = $registrar->collectErasers([]);

        self::assertSame(1, $calls, 'a failed factory does not run again in the request');
        self::assertInstanceOf(WP_Error::class, ($exporters['broken']['callback'])('jane@example.com', 1));
        self::assertInstanceOf(WP_Error::class, ($erasers['broken']['callback'])('jane@example.com', 1));
        self::assertSame('provider_unavailable', ($erasers['broken']['callback'])('jane@example.com', 1)->get_error_code());
        self::assertSame([['group_id' => 'working']], ($exporters['working']['callback'])('jane@example.com', 1)['data'], 'the other key still works');
        self::assertCount(1, $logger->records);
        self::assertSame('critical', $logger->records[0]['level']);
        self::assertSame(RuntimeException::class, $logger->records[0]['context']['exception']);
    }

    #[Test]
    public function aFactoryThatBuildsNoProviderOrAnotherKeysFailsClosed(): void
    {
        $logger = new RecordingLogger();
        $registrar = new PrivacyRegistrar($this->gate(), $logger);
        $registrar->addProviderFactory('not-a-provider', static fn (): object => new stdClass());
        $registrar->addProviderFactory('wrong-key', fn (): PersonalDataProviderInterface => $this->makeProvider('another', 'Another'));

        $exporters = $registrar->collectExporters([]);

        self::assertSame('provider_unavailable', ($exporters['not-a-provider']['callback'])('a@example.com', 1)->get_error_code());
        self::assertSame('provider_unavailable', ($exporters['wrong-key']['callback'])('a@example.com', 1)->get_error_code());
        self::assertArrayNotHasKey('another', $exporters);
        self::assertSame([LogicException::class, LogicException::class], array_map(static fn (array $r): string => $r['context']['exception'], $logger->records));
        self::assertStringContainsString('stdClass', $logger->records[0]['context']['message']);
        self::assertStringContainsString('"another"', $logger->records[1]['context']['message']);
    }

    #[Test]
    public function aFactoryAddedLaterBuildsOnlyItself(): void
    {
        $registrar = new PrivacyRegistrar($this->gate(), new RecordingLogger());
        $first = 0;
        $registrar->addProviderFactory('first', function () use (&$first): PersonalDataProviderInterface {
            ++$first;

            return $this->makeProvider('first', 'First');
        });
        $registrar->collectExporters([]);

        $second = 0;
        $registrar->addProviderFactory('second', function () use (&$second): PersonalDataProviderInterface {
            ++$second;

            return $this->makeProvider('second', 'Second');
        });
        $exporters = $registrar->collectExporters([]);

        self::assertSame([1, 1], [$first, $second]);
        self::assertSame(['first', 'second'], array_keys($exporters));
    }

    #[Test]
    public function aFactoryNeedsAKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new PrivacyRegistrar($this->gate(), new RecordingLogger()))->addProviderFactory('', static fn (): PersonalDataProviderInterface => throw new LogicException('never'));
    }

    #[Test]
    public function aPlaceReceivesThePageThatWordPressAsksFor(): void
    {
        $user = new WP_User();
        $user->ID = 5;
        $GLOBALS['__wp_test_users_by'] = ['email' => ['jane@example.org' => $user]];
        $GLOBALS['__wp_test_caps'] = ['export_others_personal_data' => true, 'erase_others_personal_data' => true];
        $places = new PersonalDataPlaces(new PersonalData(new ServiceLocator(['shop.long' => static fn (): LongPlace => new LongPlace()])), new WpRequestFactory(), 'shop');
        $registrar = new PrivacyRegistrar($this->gate(), new NullLogger(), $places);

        try {
            foreach ([$registrar->collectExporters([]), $registrar->collectErasers([])] as $callbacks) {
                $callback = $callbacks['shop:shop.long']['callback'];

                self::assertFalse($callback('jane@example.org', 1)['done']);
                self::assertTrue($callback('jane@example.org', 2)['done'], 'the second page goes on, and does not start again');
            }
        } finally {
            unset($GLOBALS['__wp_test_users_by']);
        }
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

    private function gate(): WpCallbackGate
    {
        $gate = FrontKernel::get(WpCallbackGate::class);
        self::assertInstanceOf(WpCallbackGate::class, $gate);

        return $gate;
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
