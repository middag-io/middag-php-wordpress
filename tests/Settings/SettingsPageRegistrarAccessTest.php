<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Settings;

use LogicException;
use Middag\WordPress\Settings\Field;
use Middag\WordPress\Settings\Section;
use Middag\WordPress\Settings\SettingsPageRegistrar;
use Middag\WordPress\Settings\Tab;
use Middag\WordPress\Tests\Http\Routing\FrontEntryTestCase;
use Middag\WordPress\Tests\Runtime\Fixture\FrontKernel;
use Middag\WordPress\Tests\Security\Fixture\CallbackActions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use ReflectionParameter;
use WpDieSignal;

/**
 * WP-008, rule 23, "Settings screens": a Settings page takes a mapped
 * capability key with no default, WordPress's `options.php` save checks the
 * product's capability through `option_page_capability_<group>`, and the
 * page callback runs its render only when the callback gate grants the
 * page's named domain action.
 *
 * The registrar and its gate are the ones the product's compiled container
 * holds.
 *
 * @internal
 */
#[CoversClass(SettingsPageRegistrar::class)]
final class SettingsPageRegistrarAccessTest extends FrontEntryTestCase
{
    private const string CAPABILITY = FrontKernel::CAPABILITIES['orders.view'];

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__wp_test_settings'] = [];
        $GLOBALS['__wp_test_settings_sections'] = [];
        $GLOBALS['__wp_test_settings_fields'] = [];
        $GLOBALS['__wp_test_admin_submenus'] = [];
        $this->boot();
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_settings'], $GLOBALS['__wp_test_settings_sections'], $GLOBALS['__wp_test_settings_fields'], $GLOBALS['__wp_test_admin_submenus']);
        parent::tearDown();
    }

    #[Test]
    public function takesAMappedKeyWithNoDefault(): void
    {
        foreach (['register' => 'capabilityKey', 'addPage' => 'capabilityKey'] as $method => $name) {
            $parameter = array_values(array_filter((new ReflectionMethod(SettingsPageRegistrar::class, $method))->getParameters(), static fn (ReflectionParameter $p): bool => $p->getName() === $name))[0] ?? null;
            self::assertNotNull($parameter, $method . '() takes $' . $name);
            self::assertFalse($parameter->isOptional(), $method . '() has no default capability');
            self::assertSame('string', (string) $parameter->getType(), $method . '() takes a domain key, never a capability enum');
        }

        // An unmapped key, a core capability and the mapped capability itself
        // are not keys of the map: the registration fails and registers nothing.
        foreach (['orders.missing', 'manage_options', self::CAPABILITY] as $key) {
            try {
                $this->settingsPages()->register('acme', 'acme_group', $this->tabs(), $key);
                self::fail('register() accepted the key ' . $key);
            } catch (LogicException $logicException) {
                self::assertStringContainsString($key, $logicException->getMessage());
            }

            try {
                $this->settingsPages()->addPage('options-general.php', 'acme', 'Acme', 'Acme', $key, CallbackActions::class, 'settingsPage', static function (): void {});
                self::fail('addPage() accepted the key ' . $key);
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        self::assertSame([], $GLOBALS['__wp_test_settings']);
        self::assertSame([], $GLOBALS['__wp_test_admin_submenus']);
        self::assertArrayNotHasKey('option_page_capability_acme_group', $GLOBALS['__wp_test_filters']);

        // A mapped key: the menu and every setting carry the mapped capability.
        $this->settingsPages()->register('acme', 'acme_group', $this->tabs(), 'orders.view');
        $this->settingsPages()->addPage('options-general.php', 'acme', 'Acme', 'Acme', 'orders.view', CallbackActions::class, 'settingsPage', static function (): void {});

        self::assertSame(self::CAPABILITY, $GLOBALS['__wp_test_admin_submenus']['acme']['capability']);
        self::assertSame('options-general.php', $GLOBALS['__wp_test_admin_submenus']['acme']['parent_slug']);
        self::assertArrayHasKey('acme_name', $GLOBALS['__wp_test_settings']);
    }

    #[Test]
    public function theOptionsSaveChecksTheProductCapability(): void
    {
        $this->settingsPages()->register('acme', 'acme_group', $this->tabs(), 'orders.view');

        // wp-admin/options.php: apply_filters("option_page_capability_{$option_page}", 'manage_options').
        $filters = $GLOBALS['__wp_test_filters']['option_page_capability_acme_group'] ?? [];
        self::assertCount(1, $filters);
        $filter = $filters[0]['callback'];
        self::assertIsCallable($filter);
        self::assertSame(self::CAPABILITY, $filter('manage_options'));

        // No other group is touched.
        self::assertArrayNotHasKey('option_page_capability_other_group', $GLOBALS['__wp_test_filters']);

        // The save of each setting rechecks the same capability: a user
        // without it keeps the stored value.
        $sanitize = $GLOBALS['__wp_test_settings']['acme_name']['args']['sanitize_callback'];
        self::assertIsCallable($sanitize);
        $GLOBALS['__wp_test_options']['acme_name'] = 'stored';
        $GLOBALS['__wp_test_caps'] = ['manage_options' => true];
        self::assertSame('stored', $sanitize('changed'));
        $GLOBALS['__wp_test_caps'] = [self::CAPABILITY => true];
        self::assertSame('changed', $sanitize('changed'));
    }

    #[Test]
    public function aFieldNamedAfterAnOptionOfWordPressIsRefused(): void
    {
        // options.php saves every option a group lists with the group's
        // capability: a field named after a core option in the product's
        // group would let the product's capability write it.
        foreach (['default_role', 'users_can_register', 'siteurl', 'home', 'admin_email', 'active_plugins', 'template', 'wp_user_roles', 'wp_2_user_roles'] as $name) {
            $tabs = [new Tab('general', 'General', [new Section('acme_core', 'Core', [new Field('acme_name', 'Name'), new Field($name, 'Core')])])];

            try {
                $this->settingsPages()->register('acme', 'acme_settings', $tabs, 'orders.view');
                self::fail('register() accepted the field ' . $name);
            } catch (LogicException $logicException) {
                self::assertStringContainsString('"' . $name . '"', $logicException->getMessage());
            }
        }

        // Nothing of the page was staged, and the capability is not lowered.
        self::assertSame([], $GLOBALS['__wp_test_settings']);
        self::assertSame([], $GLOBALS['__wp_test_settings_sections']);
        self::assertArrayNotHasKey('option_page_capability_acme_settings', $GLOBALS['__wp_test_filters']);

        // The product's own options pass.
        $this->settingsPages()->register('acme', 'acme_settings', $this->tabs(), 'orders.view');
        self::assertArrayHasKey('option_page_capability_acme_settings', $GLOBALS['__wp_test_filters']);
    }

    #[Test]
    public function anOptionAnotherGroupRegisteredIsRefusedAsAFieldName(): void
    {
        // What register_setting() keeps and get_registered_settings() returns.
        $GLOBALS['wp_registered_settings'] = ['acme_foreign' => ['group' => 'other_settings']];

        try {
            $tabs = [new Tab('general', 'General', [new Section('acme_core', 'Core', [new Field('acme_foreign', 'Foreign')])])];

            try {
                $this->settingsPages()->register('acme', 'acme_settings', $tabs, 'orders.view');
                self::fail('register() accepted an option of another group');
            } catch (LogicException $logicException) {
                self::assertStringContainsString('"other_settings"', $logicException->getMessage());
            }

            self::assertSame([], $GLOBALS['__wp_test_settings']);
            self::assertArrayNotHasKey('option_page_capability_acme_settings', $GLOBALS['__wp_test_filters']);

            // An option the same group registered is the group's own.
            $GLOBALS['wp_registered_settings'] = ['acme_foreign' => ['group' => 'acme_settings']];
            $this->settingsPages()->register('acme', 'acme_settings', $tabs, 'orders.view');
            self::assertArrayHasKey('option_page_capability_acme_settings', $GLOBALS['__wp_test_filters']);
        } finally {
            unset($GLOBALS['wp_registered_settings']);
        }
    }

    #[Test]
    public function aWordPressOptionGroupIsRefused(): void
    {
        // options.php checks only option_page_capability_<group> before it
        // saves the group: lowering a core group would let the product's
        // capability write users_can_register and default_role ('general'),
        // or any option listed in page_options ('options').
        foreach (SettingsPageRegistrar::WORDPRESS_OPTION_GROUPS as $group) {
            try {
                $this->settingsPages()->register('acme', $group, $this->tabs(), 'orders.view');
                self::fail('register() accepted the WordPress option group ' . $group);
            } catch (LogicException $logicException) {
                self::assertStringContainsString('"' . $group . '"', $logicException->getMessage());
            }

            self::assertArrayNotHasKey('option_page_capability_' . $group, $GLOBALS['__wp_test_filters']);
        }

        self::assertSame([], $GLOBALS['__wp_test_settings']);
        self::assertSame([], $GLOBALS['__wp_test_settings_sections']);

        foreach (['general', 'options', 'reading', 'discussion', 'writing', 'media', 'privacy', 'misc', 'permalink'] as $group) {
            self::assertContains($group, SettingsPageRegistrar::WORDPRESS_OPTION_GROUPS);
        }
    }

    #[Test]
    public function thePageCallbackIsGated(): void
    {
        $rendered = 0;
        $this->settingsPages()->addPage('options-general.php', 'acme', 'Acme', 'Acme', 'orders.view', CallbackActions::class, 'settingsPage', static function () use (&$rendered): void {
            ++$rendered;
        });
        $page = $GLOBALS['__wp_test_admin_submenus']['acme']['callback'];
        self::assertIsCallable($page);

        // Anonymous, a user without the capability, and a method the page
        // does not accept: wp_die() ends the request before the render.
        self::assertSame(401, $this->open($page, 'GET'));
        $this->logIn();
        self::assertSame(403, $this->open($page, 'GET'));
        $this->logIn('orders.view');
        self::assertSame(405, $this->open($page, 'POST'));
        self::assertSame(0, $rendered);

        // A granted GET and HEAD render, with no nonce: the page only renders.
        self::assertNull($this->open($page, 'GET'));
        self::assertNull($this->open($page, 'HEAD'));
        self::assertSame(2, $rendered);
    }

    private function settingsPages(): SettingsPageRegistrar
    {
        $registrar = FrontKernel::get(SettingsPageRegistrar::class);
        self::assertInstanceOf(SettingsPageRegistrar::class, $registrar);

        return $registrar;
    }

    /**
     * @return list<Tab>
     */
    private function tabs(): array
    {
        return [new Tab('general', 'General', [new Section('acme_core', 'Core', [new Field('acme_name', 'Name')])])];
    }

    /**
     * Run the page callback as `admin.php?page=acme` would: the status of
     * `wp_die()`, or null when the render ran.
     *
     * @param array<string, string> $server
     */
    private function open(callable $page, string $method, array $server = []): ?int
    {
        $_GET = ['page' => 'acme'];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['SCRIPT_NAME'] = '/wp-admin/options-general.php';
        $_SERVER['REQUEST_URI'] = '/wp-admin/options-general.php?page=acme';

        foreach ($server as $key => $value) {
            $_SERVER[$key] = $value;
        }

        try {
            $page();
        } catch (WpDieSignal $wpDieSignal) {
            $status = $wpDieSignal->wpArgs['response'] ?? null;

            return \is_int($status) ? $status : -1;
        } finally {
            unset($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']);
        }

        return null;
    }
}
