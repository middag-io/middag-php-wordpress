<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Consumer;

use Middag\WordPress\Admin\AdminPageFallbackInterface;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Admin\MenuPage;
use Middag\WordPress\Bus\ActionSchedulerRequirement;
use Middag\WordPress\Bus\MessengerCommandRegistrar;
use Middag\WordPress\Bus\MessengerConsole;
use Middag\WordPress\Definition\DefinitionRegistrar;
use Middag\WordPress\Definition\PostTypeDefinition;
use Middag\WordPress\Privacy\Contract\PersonalDataProviderInterface;
use Middag\WordPress\Privacy\PrivacyRegistrar;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Security\CapabilityRegistrar;
use Middag\WordPress\Security\WpCapabilityMap;
use Middag\WordPress\Settings\Enum\FieldType;
use Middag\WordPress\Tests\Http\RecordingEmitter;
use Middag\WordPress\Tests\Integration\Consumer\Fixture\ConsumerKernel;
use Middag\WordPress\Tests\Integration\Consumer\Fixture\NotesPrivacyProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_Hook;
use WP_Role;
use WP_User;

/**
 * The `@api` types the WordPress consumers name (the demo's WordPress shell
 * and the WordPress boilerplate) that no other test of this suite reaches,
 * on a real WordPress, in the order of how much the consumers use them: the
 * admin menu with its fallback, the capability registrar, the messenger's
 * WP-CLI commands, the settings field types, the post type definitions, the
 * privacy registrar with a provider factory, and the Action Scheduler check.
 * The plugin is wired as the consumers wire theirs ({@see ConsumerKernel}).
 *
 * @internal
 */
#[CoversClass(AdminRouteRegistrar::class)]
#[CoversClass(MenuPage::class)]
#[CoversClass(CapabilityRegistrar::class)]
#[CoversClass(MessengerCommandRegistrar::class)]
#[CoversClass(FieldType::class)]
#[CoversClass(DefinitionRegistrar::class)]
#[CoversClass(PostTypeDefinition::class)]
#[CoversClass(PrivacyRegistrar::class)]
#[CoversClass(ActionSchedulerRequirement::class)]
final class ConsumerSurfaceOnWordPressTest extends TestCase
{
    /**
     * The admin menu globals the menu test writes to.
     */
    private const array MENU_GLOBALS = ['menu', 'submenu', '_registered_pages', 'admin_page_hooks', '_parent_pages'];

    private static int $admin = 0;

    private static int $editor = 0;

    /**
     * The hooks and admin menu globals as they were before the class ran:
     * the suite runs first, so the suites after it must see WordPress as it
     * was, not the kernel's, the registrars' and the menu's additions.
     *
     * @var array{hooks: array<string, WP_Hook>, menu: array<string, mixed>}
     */
    private static array $before = ['hooks' => [], 'menu' => []];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$before = ['hooks' => self::hooks(), 'menu' => []];

        foreach (self::MENU_GLOBALS as $name) {
            if (\array_key_exists($name, $GLOBALS)) {
                self::$before['menu'][$name] = $GLOBALS[$name];
            }
        }

        WpKernel::resetAll();

        // The activation grants the plugin's capabilities to the roles.
        ConsumerKernel::capabilities()->register();

        foreach (['admin' => 'administrator', 'editor' => 'editor'] as $name => $role) {
            $id = wp_insert_user([
                'user_login' => 'consumer_it_' . $name,
                'user_pass' => wp_generate_password(),
                'user_email' => $name . '@consumer-it.example.org',
                'role' => $role,
            ]);
            self::assertIsInt($id);
            self::${$name} = $id;
        }

        ConsumerKernel::init();
        self::assertNotNull(ConsumerKernel::container());
    }

    public static function tearDownAfterClass(): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';

        foreach ([self::$admin, self::$editor] as $id) {
            wp_delete_user($id);
        }

        ConsumerKernel::capabilities()->unregister();
        unregister_post_type('consumer_it_note');
        WpKernel::resetAll();

        $GLOBALS['wp_filter'] = self::$before['hooks'];

        foreach (self::MENU_GLOBALS as $name) {
            if (\array_key_exists($name, self::$before['menu'])) {
                $GLOBALS[$name] = self::$before['menu'][$name];
            } else {
                unset($GLOBALS[$name]);
            }
        }

        parent::tearDownAfterClass();
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        unset($GLOBALS['pagenow']);
        $_GET = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/';
        parent::tearDown();
    }

    /**
     * The admin menu of a plugin: the mapped capability goes to the menu,
     * and an admin path no route matches renders the plugin's fallback
     * inside the admin shell.
     */
    #[Test]
    public function theAdminMenuRegistersWithTheMappedCapabilityAndServesTheFallback(): void
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        wp_set_current_user(self::$admin);
        $admin = $this->service(AdminRouteRegistrar::class);

        $admin->register(new MenuPage('Consumer IT', 'Consumer IT', 'notes.manage', 'dashicons-screenoptions'), []);

        self::assertSame('consumer-it', $admin->menuSlug());
        self::assertSame(['toplevel_page_consumer-it'], $admin->pageHookSuffixes());
        self::assertArrayHasKey('toplevel_page_consumer-it', $GLOBALS['_registered_pages']);
        $entry = array_values(array_filter($GLOBALS['menu'], static fn (array $item): bool => ($item[2] ?? null) === 'consumer-it'));
        self::assertSame(ConsumerKernel::CAPABILITIES['notes.manage'], $entry[0][1] ?? null, 'the menu carries the mapped WordPress capability');

        // admin.php?page=consumer-it&route=/settings/unknown: no route
        // matches, so the plugin's fallback renders, split around the shell.
        $GLOBALS['pagenow'] = 'admin.php';
        $_GET = ['page' => 'consumer-it', 'route' => '/settings/unknown'];
        $_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=consumer-it&route=/settings/unknown';
        $admin->handleEarlyRequest();

        $recorder = $this->service(ConsumerKernel::EMITTER_ID);
        self::assertInstanceOf(RecordingEmitter::class, $recorder);
        self::assertSame(200, $recorder->status);

        ob_start();
        $admin->renderApp();
        $body = (string) ob_get_clean();

        self::assertStringContainsString('<div id="consumer-it-app" data-page="consumer-it" data-path="/settings/unknown"></div>', $recorder->body . $body);
        self::assertTrue(interface_exists(AdminPageFallbackInterface::class));
    }

    /**
     * The capability registrar grants the plugin's capabilities to real
     * roles, and its declared list is the map's own.
     */
    #[Test]
    public function theCapabilityRegistrarGrantsToRealRolesAndFeedsTheMap(): void
    {
        $registrar = ConsumerKernel::capabilities();
        $administrator = get_role('administrator');
        $editor = get_role('editor');
        self::assertInstanceOf(WP_Role::class, $administrator);
        self::assertInstanceOf(WP_Role::class, $editor);

        self::assertSame(['consumer_it_manage_notes', 'consumer_it_export_notes'], $registrar->declared());
        self::assertTrue($administrator->has_cap('consumer_it_export_notes'));
        self::assertTrue($editor->has_cap('consumer_it_manage_notes'));
        self::assertFalse($editor->has_cap('consumer_it_export_notes'));

        $editorUser = get_user_by('id', self::$editor);
        self::assertInstanceOf(WP_User::class, $editorUser);
        self::assertTrue(user_can($editorUser, 'consumer_it_manage_notes'));

        // The map the plugin builds over what the registrar declares.
        $map = new WpCapabilityMap(ConsumerKernel::CAPABILITIES, $registrar->declared());
        self::assertSame(ConsumerKernel::CAPABILITIES, $map->all());
        self::assertSame('consumer_it_manage_notes', $map->capabilityFor('notes.manage'));
    }

    /**
     * The messenger's WP-CLI commands: their names, and no registration
     * outside WP-CLI (the suite runs in PHPUnit, not in `wp`).
     */
    #[Test]
    public function theMessengerCommandsAreNamedAndOnlyRegisterUnderWpCli(): void
    {
        $registrar = new MessengerCommandRegistrar($this->service(MessengerConsole::class), 'consumer-it');

        self::assertSame(['consumer-it failed', 'consumer-it recurring run'], $registrar->commandNames());
        self::assertFalse(\defined('WP_CLI'));
        self::assertFalse($registrar->register());
    }

    /**
     * The default sanitizer of each settings field type runs WordPress's own
     * sanitizing functions.
     */
    #[Test]
    public function eachFieldTypeSanitizesWithWordPressFunctions(): void
    {
        self::assertSame('hello', (FieldType::Text->defaultSanitizer())(" <b>hello</b>\n"));
        self::assertSame('secret', (FieldType::Password->defaultSanitizer())('secret'));
        self::assertSame("line one\nline two", (FieldType::Textarea->defaultSanitizer())("line one\nline two<script>x</script>"));
        self::assertSame('jane@example.org', (FieldType::Email->defaultSanitizer())('jane@exa mple.org'));
        self::assertSame(42, (FieldType::Number->defaultSanitizer())('42'));
        self::assertSame('1', (FieldType::Checkbox->defaultSanitizer())('on'));
        self::assertSame('', (FieldType::Checkbox->defaultSanitizer())(''));
        self::assertSame(['a', 'b'], (FieldType::CheckboxList->defaultSanitizer())(['<i>a</i>', 'b']));
        self::assertSame('hourly', (FieldType::Select->defaultSanitizer())('hourly'));
        self::assertSame('<p>kept</p>alert()', (FieldType::RawHtml->defaultSanitizer())('<p>kept</p><script>alert()</script>'), 'the tag goes, its text stays');
    }

    /**
     * A post type described as data is registered with WordPress.
     */
    #[Test]
    public function aPostTypeDefinitionIsRegisteredWithWordPress(): void
    {
        (new DefinitionRegistrar())->register([
            new PostTypeDefinition('consumer_it_note', 'Note', 'Notes', args: ['supports' => ['title', 'editor']]),
        ]);

        self::assertTrue(post_type_exists('consumer_it_note'));
        $type = get_post_type_object('consumer_it_note');
        self::assertNotNull($type);
        self::assertSame('Notes', $type->labels->name);
        self::assertSame('Add New Note', $type->labels->add_new_item);
        self::assertFalse($type->public);
        self::assertTrue(post_type_supports('consumer_it_note', 'editor'));
    }

    /**
     * The privacy registrar of the plugin's container adds a provider from a
     * factory, builds it when WordPress asks for the exporters, and runs it
     * only for a user who holds the plugin's capability.
     */
    #[Test]
    public function thePrivacyRegistrarBuildsTheProviderFromItsFactoryAndGatesIt(): void
    {
        // WordPress registers its own exporters and erasers on these hooks:
        // only the registrar's additions go, even when an assertion fails.
        $hooks = self::hooks();

        try {
            $this->assertPrivacyRegistrar();
        } finally {
            foreach (['wp_privacy_personal_data_exporters', 'wp_privacy_personal_data_erasers'] as $hook) {
                if (isset($hooks[$hook])) {
                    $GLOBALS['wp_filter'][$hook] = $hooks[$hook];
                } else {
                    unset($GLOBALS['wp_filter'][$hook]);
                }
            }
        }
    }

    /**
     * Action Scheduler is loaded by the time the plugin boots, as the
     * messenger needs it.
     */
    #[Test]
    public function actionSchedulerIsLoaded(): void
    {
        self::assertTrue(ActionSchedulerRequirement::isLoaded());
        ActionSchedulerRequirement::assert(ConsumerKernel::class);
    }

    /**
     * A copy of every hook, each WP_Hook cloned, so a later change to the
     * live hooks leaves the copy as it was.
     *
     * @return array<string, WP_Hook>
     */
    private static function hooks(): array
    {
        $hooks = [];

        foreach ($GLOBALS['wp_filter'] ?? [] as $name => $hook) {
            if ($hook instanceof WP_Hook) {
                $hooks[(string) $name] = clone $hook;
            }
        }

        return $hooks;
    }

    private function assertPrivacyRegistrar(): void
    {
        $privacy = $this->service(PrivacyRegistrar::class);
        $built = 0;
        $privacy->addProviderFactory(NotesPrivacyProvider::KEY, static function () use (&$built): PersonalDataProviderInterface {
            ++$built;

            return new NotesPrivacyProvider();
        });
        $privacy->register();

        self::assertSame([NotesPrivacyProvider::KEY], $privacy->getRegisteredKeys());
        self::assertSame(0, $built, 'no provider is built before WordPress asks');

        $exporters = apply_filters('wp_privacy_personal_data_exporters', []);
        $erasers = apply_filters('wp_privacy_personal_data_erasers', []);
        self::assertIsArray($exporters);
        self::assertIsArray($erasers);
        self::assertSame('Consumer notes', $exporters[NotesPrivacyProvider::KEY]['exporter_friendly_name'] ?? null);
        self::assertSame('Consumer notes', $erasers[NotesPrivacyProvider::KEY]['eraser_friendly_name'] ?? null);
        self::assertSame(1, $built, 'built once for both filters');

        $export = $exporters[NotesPrivacyProvider::KEY]['callback'];

        wp_set_current_user(self::$editor);
        $refused = $export('jane@example.org', 1);
        self::assertInstanceOf(WP_Error::class, $refused);
        self::assertSame('forbidden', $refused->get_error_code());

        wp_set_current_user(self::$admin);
        $result = $export('jane@example.org', 1);
        self::assertIsArray($result);
        self::assertTrue($result['done']);
        self::assertSame('jane@example.org', $result['data'][0]['data'][0]['value'] ?? null);
    }

    /**
     * @template T of object
     *
     * @param class-string<T>|string $id
     *
     * @return ($id is class-string<T> ? T : object)
     */
    private function service(string $id): object
    {
        $service = ConsumerKernel::get($id);
        self::assertIsObject($service);

        if (class_exists($id) || interface_exists($id)) {
            self::assertInstanceOf($id, $service);
        }

        return $service;
    }
}
