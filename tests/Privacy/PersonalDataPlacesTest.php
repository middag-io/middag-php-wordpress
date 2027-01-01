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

use DateTimeImmutable;
use Middag\Framework\Filesystem\Contract\OpenFileInterface;
use Middag\Framework\Privacy\Contract\StoredMessagesInterface;
use Middag\Framework\Privacy\PersonalData;
use Middag\Framework\Privacy\PlaceErasure;
use Middag\Framework\Privacy\StoredMessage;
use Middag\Framework\Privacy\StoredMessagesPlace;
use Middag\Framework\Privacy\StoredMessageState;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Privacy\PersonalDataPlaces;
use Middag\WordPress\Tests\Integration\Bus\Fixture\GradeCommand;
use Middag\WordPress\Tests\Integration\Privacy\Fixture\Places\NotesPlace;
use Middag\WordPress\Tests\Integration\Privacy\Fixture\Places\OrdersPlace;
use Middag\WordPress\Tests\Privacy\Fixture\LongPlace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use WP_Error;
use WP_User;
use WP_User_Request;

/**
 * The answer that the privacy tool of WordPress gets for a place. The tool
 * itself runs in `tests/Integration/Privacy/PersonalDataPlacesTest`.
 *
 * @internal
 */
final class PersonalDataPlacesTest extends TestCase
{
    private const string EMAIL = 'jane@example.org';

    private PersonalDataPlaces $places;

    protected function setUp(): void
    {
        $user = new WP_User();
        $user->ID = 5;
        $GLOBALS['__wp_test_users_by'] = ['email' => [self::EMAIL => $user]];
        $GLOBALS['__wp_test_caps'] = ['export_others_personal_data' => true, 'erase_others_personal_data' => true];
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://site.test', 'siteurl' => 'https://site.test'];
        OrdersPlace::$orders = [5 => [['number' => 7]], 6 => [['number' => 8]]];
        OrdersPlace::$invoices = 0;
        NotesPlace::$fails = false;
        NotesPlace::$notes = [];
        $this->places = new PersonalDataPlaces(new PersonalData(new ServiceLocator([
            'shop.orders' => static fn (): OrdersPlace => new OrdersPlace(),
            'shop.notes' => static fn (): NotesPlace => new NotesPlace(),
        ])), new WpRequestFactory(), 'shop');
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_users_by'], $GLOBALS['__wp_test_caps'], $GLOBALS['__wp_test_user_requests'], $GLOBALS['__wp_test_did_action'], $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_transients'], $GLOBALS['__wp_test_transient_deadline'], $GLOBALS['__wp_test_user_id'], $_POST['id']);
        OrdersPlace::$orders = [];
        NotesPlace::$erasure = null;
        NotesPlace::$notes = [];
        NotesPlace::$fails = false;
    }

    #[Test]
    #[DataProvider('sizes')]
    public function eachItemIsInOnePageAndTheLastPageSaysSo(int $items, int $pages): void
    {
        OrdersPlace::$orders[5] = array_map(static fn (int $number): array => ['number' => $number], range(1, $items));
        $ids = [];
        $page = 0;

        do {
            $answer = $this->places->export('shop.orders', self::EMAIL, ++$page);
            self::assertIsArray($answer);
            array_push($ids, ...array_column($answer['data'], 'item_id'));
        } while (!$answer['done']);

        self::assertSame($pages, $page);
        self::assertSame(array_map(static fn (int $number): string => 'shop:shop.orders-' . $number, range(1, $items)), $ids);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function sizes(): iterable
    {
        yield 'one item' => [1, 1];

        yield 'a full page' => [100, 1];

        yield 'one more than a page' => [100 + 1, 2];
    }

    #[Test]
    public function anErasureInPartsSaysWhatStaysOnceWithTheWholeCount(): void
    {
        $answers = [$this->longPlace()->erase('shop.long', self::EMAIL, 1), $this->longPlace()->erase('shop.long', self::EMAIL, 2)];

        self::assertSame([
            ['items_removed' => true, 'items_retained' => true, 'messages' => [], 'done' => false],
            ['items_removed' => false, 'items_retained' => true, 'messages' => ['"shop.long" kept 3 item(s): tax_law.'], 'done' => true],
        ], $answers);
    }

    #[Test]
    public function aPartWithNoItemIsNotTheLastOne(): void
    {
        $first = $this->longPlace()->export('shop.long', self::EMAIL, 1);
        $last = $this->longPlace()->export('shop.long', self::EMAIL, 2);

        self::assertSame(['data' => [], 'done' => false], $first);
        self::assertIsArray($last);
        self::assertTrue($last['done']);
        self::assertSame(['shop:shop.long-1'], array_column($last['data'], 'item_id'));
    }

    #[Test]
    public function aPageThatDoesNotKnowWhereToGoOnIsAnError(): void
    {
        $this->longPlace()->erase('shop.long', self::EMAIL, 1);
        $GLOBALS['__wp_test_transients'] = [];

        foreach ([$this->longPlace()->export('shop.long', self::EMAIL, 2), $this->longPlace()->erase('shop.long', self::EMAIL, 2)] as $answer) {
            self::assertInstanceOf(WP_Error::class, $answer);
            self::assertSame('personal_data_restart', $answer->get_error_code());
        }
    }

    /** Two administrators, two requests, or a copy and an erasure at the same time never go on from each other's page. */
    #[Test]
    public function wherePagesStoppedIsOfOneAdministratorOneRequestAndOneOperation(): void
    {
        $GLOBALS['__wp_test_user_id'] = 1;
        $_POST['id'] = '31';
        $this->longPlace()->erase('shop.long', self::EMAIL, 1);
        $stops = fn (string $operation): bool => $this->longPlace()->{$operation}('shop.long', self::EMAIL, 2) instanceof WP_Error;

        self::assertTrue($stops('export'), 'the other operation');

        $_POST['id'] = '32';
        self::assertTrue($stops('erase'), 'another request');

        $_POST['id'] = '31';
        $GLOBALS['__wp_test_user_id'] = 2;
        self::assertTrue($stops('erase'), 'another administrator');

        $GLOBALS['__wp_test_user_id'] = 1;
        self::assertFalse($stops('erase'), 'the same one goes on');
    }

    #[Test]
    #[DataProvider('reasons')]
    public function theCopySaysInWordsWhyAMessageStays(string $state, string $words): void
    {
        $stored = new StoredMessage('action-1', new Envelope(new GradeCommand(5, 'A')), new DateTimeImmutable('@0'), StoredMessageState::from($state), static fn (): bool => true);
        $store = new readonly class($stored) implements StoredMessagesInterface {
            public function __construct(private StoredMessage $stored) {}

            public function messages(?string $after = null): iterable
            {
                return [$this->stored];
            }
        };
        $places = new PersonalDataPlaces(new PersonalData(new ServiceLocator([StoredMessagesPlace::name() => static fn (): StoredMessagesPlace => new StoredMessagesPlace($store)])), new WpRequestFactory(), 'shop');

        $answer = $places->export(StoredMessagesPlace::name(), self::EMAIL, 1);
        self::assertIsArray($answer);
        $fields = array_column($answer['data'][0]['data'], 'value', 'name');

        if ($words === '') {
            self::assertArrayNotHasKey('kept_because', $fields);
        } else {
            self::assertStringContainsString($words, $fields['kept_because']);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function reasons(): iterable
    {
        yield 'it will still run' => ['queued', 'waits to run'];

        yield 'it is being repeated' => ['retrying', 'is being repeated'];

        yield 'it goes with the erasure' => ['failed', ''];
    }

    #[Test]
    public function aValueThatIsNotTextIsWrittenAsText(): void
    {
        NotesPlace::$notes = [['text' => 'olá', 'price' => 10.0, 'sent' => false, 'none' => null, 'tags' => ['a/b', 'é'], 3 => "Jos\xe9"]];

        $answer = $this->places->export('shop.notes', self::EMAIL, 1);

        self::assertIsArray($answer);
        self::assertSame(['text' => 'olá', 'price' => '10.0', 'sent' => 'false', 'none' => '', 'tags' => '["a/b","é"]', '3' => 'Jos?'], array_column($answer['data'][0]['data'], 'value', 'name'));
    }

    #[Test]
    public function aValueWithNoTextIsAnError(): void
    {
        NotesPlace::$notes = [['ratio' => NAN]];

        $answer = $this->places->export('shop.notes', self::EMAIL, 1);

        self::assertInstanceOf(WP_Error::class, $answer);
        self::assertSame('personal_data_unreadable', $answer->get_error_code());
    }

    #[Test]
    public function thePersonIsTheOneOfTheRequest(): void
    {
        $_POST['id'] = '31';
        $request = new WP_User_Request();
        $request->email = self::EMAIL;
        $request->user_id = '5';
        $GLOBALS['__wp_test_user_requests'] = [31 => $request];

        // The account has another e-mail now, or none.
        $GLOBALS['__wp_test_users_by'] = [];
        $answer = $this->places->export('shop.orders', self::EMAIL, 1);
        self::assertIsArray($answer);
        self::assertSame('7', $answer['data'][0]['data'][0]['value']);

        // Somebody else has the e-mail now.
        $request->user_id = '6';
        $user = new WP_User();
        $user->ID = 5;
        $GLOBALS['__wp_test_users_by'] = ['email' => [self::EMAIL => $user]];

        foreach ([$this->places->export('shop.orders', self::EMAIL, 1), $this->places->erase('shop.orders', self::EMAIL, 1)] as $answer) {
            self::assertInstanceOf(WP_Error::class, $answer);
            self::assertSame('personal_data_other_account', $answer->get_error_code());
        }

        self::assertCount(2, OrdersPlace::$orders);
    }

    #[Test]
    public function aPlaceThatFailsIsAnErrorAlsoAfterItGaveSomething(): void
    {
        NotesPlace::$fails = true;
        NotesPlace::$notes = [['text' => 'half']];

        foreach ([$this->places->export('shop.notes', self::EMAIL, 1), $this->places->erase('shop.notes', self::EMAIL, 1)] as $answer) {
            self::assertInstanceOf(WP_Error::class, $answer);
            self::assertSame('personal_data_failed', $answer->get_error_code());
            self::assertStringContainsString('shop.notes', $answer->get_error_message());
            self::assertStringNotContainsString('jane', $answer->get_error_message());
        }
    }

    #[Test]
    public function aFileIsClosedAndIsAnError(): void
    {
        $file = $this->createMock(OpenFileInterface::class);
        $file->expects(self::once())->method('close');
        NotesPlace::$notes = [['photo' => ['content' => $file]]];

        $answer = $this->places->export('shop.notes', self::EMAIL, 1);

        self::assertInstanceOf(WP_Error::class, $answer);
        self::assertSame('personal_data_file', $answer->get_error_code());
    }

    #[Test]
    public function theErasureSaysWhatIsGoneAndWhatStays(): void
    {
        OrdersPlace::$invoices = 2;

        self::assertSame(
            ['items_removed' => true, 'items_retained' => true, 'messages' => ['"shop.orders" kept 2 item(s): tax_law.'], 'done' => true],
            $this->places->erase('shop.orders', self::EMAIL, 1),
        );
        self::assertSame([6], array_keys(OrdersPlace::$orders));

        OrdersPlace::$invoices = 0;
        self::assertSame(['items_removed' => false, 'items_retained' => false, 'messages' => [], 'done' => true], $this->places->erase('shop.orders', self::EMAIL, 1), 'again, with nothing left');
    }

    #[Test]
    public function whatIsDetachedCountsAsRemovedAndWhatEndsByItselfIsSaid(): void
    {
        NotesPlace::$erasure = PlaceErasure::of(detached: 1)->withExpiring(7, 3);

        self::assertSame(
            ['items_removed' => true, 'items_retained' => true, 'messages' => ['"shop.notes" has 3 item(s) that are gone by themselves within 7 day(s).'], 'done' => true],
            $this->places->erase('shop.notes', self::EMAIL, 1),
        );
    }

    #[Test]
    public function anEmailWithNoAccountReachesNobody(): void
    {
        self::assertSame(['data' => [], 'done' => true], $this->places->export('shop.orders', 'nobody@example.org', 1));
        self::assertSame(['No account has this e-mail, so "shop.orders" was not searched.'], $this->places->erase('shop.orders', 'nobody@example.org', 1)['messages']);
        self::assertCount(2, OrdersPlace::$orders);
    }

    #[Test]
    public function eachOperationAsksForItsOwnCapability(): void
    {
        $GLOBALS['__wp_test_caps'] = ['export_others_personal_data' => true];
        self::assertIsArray($this->places->export('shop.orders', self::EMAIL, 1));
        self::assertInstanceOf(WP_Error::class, $this->places->erase('shop.orders', self::EMAIL, 1));

        $GLOBALS['__wp_test_caps'] = ['erase_others_personal_data' => true];
        self::assertInstanceOf(WP_Error::class, $this->places->export('shop.orders', self::EMAIL, 1));
        self::assertCount(2, OrdersPlace::$orders);
    }

    private function longPlace(): PersonalDataPlaces
    {
        return new PersonalDataPlaces(new PersonalData(new ServiceLocator(['shop.long' => static fn (): LongPlace => new LongPlace()])), new WpRequestFactory(), 'shop');
    }
}
