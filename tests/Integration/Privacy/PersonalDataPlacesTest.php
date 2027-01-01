<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Privacy;

use Closure;
use Middag\Framework\Filesystem\LocalFilesystem;
use Middag\WordPress\Runtime\WpBootFailurePrivacy;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Integration\Database\Fixture\AcmeTransactionKernel;
use Middag\WordPress\Tests\Integration\Privacy\Fixture\Places\NotesPlace;
use Middag\WordPress\Tests\Integration\Privacy\Fixture\Places\OrdersPlace;
use Middag\WordPress\Tests\Integration\Privacy\Fixture\PlacesKernel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WP_Error;

/**
 * The privacy tool of WordPress is the way in: its own Ajax handlers, with a
 * request that somebody made, reach the places that the modules declare, and a
 * request is complete only when every place answered.
 *
 * @internal
 */
final class PersonalDataPlacesTest extends TestCase
{
    private const string EMAIL = 'jane@example.org';

    private int $jane = 0;

    private int $other = 0;

    private int $request = 0;

    /** @var array<string, mixed> */
    private array $filters = [];

    protected function setUp(): void
    {
        foreach (['ajax-actions', 'privacy-tools', 'user', 'file'] as $file) {
            require_once ABSPATH . 'wp-admin/includes/' . $file . '.php';
        }

        $this->filters = array_map(static fn (object $hook): object => clone $hook, $GLOBALS['wp_filter']);
        remove_all_filters('wp_privacy_personal_data_exporters');
        remove_all_filters('wp_privacy_personal_data_erasers');
        // What marks a request as complete, which WordPress adds in the admin.
        add_filter('wp_privacy_personal_data_erasure_page', 'wp_privacy_process_personal_data_erasure_page', 10, 5);
        add_filter('wp_doing_ajax', '__return_true');
        add_filter('wp_die_ajax_handler', static fn (): callable => static function (): never {
            throw new RuntimeException('the end of the answer');
        });

        $this->jane = $this->user('places-jane', self::EMAIL);
        $this->other = $this->user('places-other', 'other@example.org');
        OrdersPlace::$orders = [$this->jane => [['number' => 7, 'paid' => true, 'items' => ['é', 'b'], 'note' => null]], $this->other => [['number' => 8]]];
        OrdersPlace::$invoices = 0;
        NotesPlace::$fails = false;
        NotesPlace::$notes = [];

        WpKernel::resetAll();
        PlacesKernel::init();
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        wp_delete_user($this->jane);
        wp_delete_user($this->other);

        if ($this->request > 0) {
            wp_delete_post($this->request, true);
        }

        wp_set_current_user(0);
        $GLOBALS['wp_filter'] = $this->filters;
        $_POST = [];
        $_REQUEST = [];
    }

    #[Test]
    public function eachPlaceIsAnExporterAndAnEraserOfThePlugin(): void
    {
        $exporters = apply_filters('wp_privacy_personal_data_exporters', []);
        $erasers = apply_filters('wp_privacy_personal_data_erasers', []);

        self::assertEqualsCanonicalizing(['places:middag.sessions', 'places:shop.notes', 'places:shop.orders'], array_keys($exporters));
        self::assertEqualsCanonicalizing(['places:middag.sessions', 'places:shop.notes', 'places:shop.orders'], array_keys($erasers));
    }

    #[Test]
    public function aPluginWithNoPlaceOfItsOwnHasTheOneOfItsSessions(): void
    {
        WpKernel::resetAll();
        remove_all_filters('wp_privacy_personal_data_exporters');
        AcmeTransactionKernel::init();

        $exporters = array_keys(apply_filters('wp_privacy_personal_data_exporters', []));
        self::assertCount(1, $exporters);
        self::assertStringEndsWith(':middag.sessions', $exporters[0]);
    }

    #[Test]
    public function theToolExportsTheDataOfThePersonAndOfNobodyElse(): void
    {
        [$success, $answer] = $this->ask('export', 'shop.orders');

        self::assertTrue($success);
        self::assertTrue($answer['done']);
        self::assertSame([[
            'group_id' => 'places:shop.orders',
            'group_label' => 'places:shop.orders',
            'item_id' => 'places:shop.orders-1',
            'data' => [['name' => 'number', 'value' => '7'], ['name' => 'paid', 'value' => 'true'], ['name' => 'items', 'value' => '["é","b"]'], ['name' => 'note', 'value' => '']],
        ]], $answer['data']);
    }

    #[Test]
    public function aLargePlaceIsExportedInPagesWithEachItemOnce(): void
    {
        OrdersPlace::$orders[$this->jane] = array_map(static fn (int $number): array => ['number' => $number], range(1, 200));
        $numbers = [];
        $done = [];

        foreach ([1, 2] as $page) {
            [, $answer] = $this->ask('export', 'shop.orders', $page);
            $done[] = $answer['done'];
            array_push($numbers, ...array_map(static fn (array $item): int => (int) $item['data'][0]['value'], $answer['data']));
        }

        self::assertSame([false, true], $done);
        self::assertSame(range(1, 200), $numbers);
    }

    #[Test]
    public function theToolErasesThePersonAndSaysWhatStays(): void
    {
        OrdersPlace::$invoices = 2;

        [$success, $answer] = $this->ask('erase', 'shop.orders');

        self::assertTrue($success);
        self::assertSame([true, true, ['"shop.orders" kept 2 item(s): tax_law.'], true], [$answer['items_removed'], $answer['items_retained'], $answer['messages'], $answer['done']]);
        self::assertSame([$this->other], array_keys(OrdersPlace::$orders));
    }

    #[Test]
    public function theRequestIsCompleteOnlyWithTheLastEraser(): void
    {
        $this->ask('erase', 'shop.notes');
        $first = get_post_status($this->request);
        $this->ask('erase', 'shop.orders');

        self::assertEqualsCanonicalizing(['request-confirmed', 'request-completed'], [$first, get_post_status($this->request)]);
    }

    /**
     * A place that was erased before may have changed the e-mail of the account.
     */
    #[Test]
    public function thePersonIsTheOneOfTheRequestAlsoWithoutTheEmail(): void
    {
        $before = function (): void {
            wp_update_user(['ID' => $this->jane, 'user_email' => 'gone@example.org']);
        };

        [$success, $answer] = $this->ask('erase', 'shop.orders', before: $before);

        self::assertTrue($success);
        self::assertTrue($answer['items_removed']);
        self::assertSame([$this->other], array_keys(OrdersPlace::$orders));
    }

    #[Test]
    public function anEmailThatSomebodyElseHasNowErasesNobody(): void
    {
        $before = function (): void {
            wp_update_user(['ID' => $this->jane, 'user_email' => 'new@example.org']);
            wp_update_user(['ID' => $this->other, 'user_email' => self::EMAIL]);
        };

        foreach (['export', 'erase'] as $operation) {
            wp_update_user(['ID' => $this->other, 'user_email' => 'other@example.org']);
            wp_update_user(['ID' => $this->jane, 'user_email' => self::EMAIL]);
            [$success, $answer] = $this->ask($operation, 'shop.orders', before: $before);

            self::assertFalse($success);
            self::assertSame('personal_data_other_account', $answer[0]['code']);
        }

        self::assertCount(2, OrdersPlace::$orders);
    }

    #[Test]
    public function aPluginThatDidNotBootStopsTheRequest(): void
    {
        WpKernel::resetAll();
        remove_all_filters('wp_privacy_personal_data_erasers');
        remove_all_filters('wp_privacy_personal_data_exporters');
        (new WpBootFailurePrivacy('places'))->register();

        foreach (['wp_privacy_personal_data_exporters', 'wp_privacy_personal_data_erasers'] as $hook) {
            $answer = apply_filters($hook, [])['places:']['callback'](self::EMAIL, 1);
            self::assertInstanceOf(WP_Error::class, $answer);
            self::assertSame('plugin_inactive', $answer->get_error_code());
        }
    }

    /**
     * WordPress stops the request at an error, and does not mark it as complete.
     */
    #[Test]
    public function aPlaceThatFailsNeverLooksDone(): void
    {
        NotesPlace::$fails = true;
        NotesPlace::$notes = [['text' => 'half']];

        foreach (['export', 'erase'] as $operation) {
            [$success, $answer] = $this->ask($operation, 'shop.notes');

            self::assertFalse($success, $operation);
            self::assertSame('personal_data_failed', $answer[0]['code']);
            self::assertStringNotContainsString(self::EMAIL, (string) json_encode($answer), 'the failure is in the log of the plugin');
            self::assertNotSame('request-completed', get_post_status($this->request));
        }
    }

    #[Test]
    public function aFileIsNotLeftOutInSilence(): void
    {
        $folder = sys_get_temp_dir() . '/places-' . bin2hex(random_bytes(4));
        $files = new LocalFilesystem($folder);
        $files->write('photo.png', 'a photo');
        $file = $files->open('photo.png');
        NotesPlace::$notes = [['text' => 'one'], ['photo' => ['content' => $file]]];

        try {
            [$success, $answer] = $this->ask('export', 'shop.notes');
            self::assertFalse($success);
            self::assertSame('personal_data_file', $answer[0]['code']);
        } finally {
            $file->close();
            $files->delete('photo.png');
            @rmdir($folder);
        }
    }

    #[Test]
    public function anEmailWithNoAccountReachesNobody(): void
    {
        $before = OrdersPlace::$orders;
        $exporters = apply_filters('wp_privacy_personal_data_exporters', []);
        $erasers = apply_filters('wp_privacy_personal_data_erasers', []);

        self::assertSame(['data' => [], 'done' => true], $exporters['places:shop.orders']['callback']('nobody@example.org', 1));
        $answer = $erasers['places:shop.orders']['callback']('nobody@example.org', 1);
        self::assertSame(['No account has this e-mail, so "shop.orders" was not searched.'], $answer['messages']);
        self::assertFalse($answer['items_removed']);
        self::assertSame($before, OrdersPlace::$orders);
    }

    #[Test]
    public function whoMayNotUseTheToolGetsAnError(): void
    {
        wp_set_current_user($this->other);

        foreach (['wp_privacy_personal_data_exporters', 'wp_privacy_personal_data_erasers'] as $hook) {
            $answer = apply_filters($hook, [])['places:shop.orders']['callback'](self::EMAIL, 1);
            self::assertInstanceOf(WP_Error::class, $answer);
            self::assertSame('forbidden', $answer->get_error_code());
        }

        self::assertArrayHasKey($this->jane, OrdersPlace::$orders);
    }

    /**
     * One call of the tool, by the handler that `admin-ajax.php` calls.
     *
     * @return array{bool, mixed}
     */
    private function ask(string $operation, string $place, int $page = 1, ?Closure $before = null): array
    {
        $filter = $operation === 'export' ? 'wp_privacy_personal_data_exporters' : 'wp_privacy_personal_data_erasers';
        $index = (int) array_search('places:' . $place, array_keys(apply_filters($filter, [])), true) + 1;

        if ($this->request > 0 && $page === 1) {
            wp_delete_post($this->request, true);
        }

        $request = $page > 1 ? $this->request : wp_create_user_request(self::EMAIL, $operation === 'export' ? 'export_personal_data' : 'remove_personal_data', [], 'confirmed');
        self::assertIsInt($request);
        $this->request = $request;

        if ($before instanceof Closure) {
            $before();
        }
        $_POST = [
            'id' => $request,
            $operation === 'export' ? 'exporter' : 'eraser' => $index,
            'page' => $page,
            'sendAsEmail' => 'false',
            'security' => wp_create_nonce('wp-privacy-' . $operation . '-personal-data-' . $request),
        ];
        $_REQUEST = [
            'id' => $request,
            $operation === 'export' ? 'exporter' : 'eraser' => $index,
            'page' => $page,
            'sendAsEmail' => 'false',
            'security' => wp_create_nonce('wp-privacy-' . $operation . '-personal-data-' . $request),
        ];
        ob_start();

        try {
            $operation === 'export' ? wp_ajax_wp_privacy_export_personal_data() : wp_ajax_wp_privacy_erase_personal_data();
        } catch (RuntimeException) {
            // wp_die() ends the request here.
        } finally {
            $answer = json_decode((string) ob_get_clean(), true);
        }

        self::assertIsArray($answer);

        return [$answer['success'], $answer['data']];
    }

    private function user(string $login, string $email): int
    {
        $existing = get_user_by('login', $login);

        if ($existing !== false) {
            wp_delete_user($existing->ID);
        }

        $id = wp_insert_user(['user_login' => $login, 'user_pass' => wp_generate_password(), 'user_email' => $email, 'role' => 'subscriber']);
        self::assertIsInt($id);

        return $id;
    }
}
