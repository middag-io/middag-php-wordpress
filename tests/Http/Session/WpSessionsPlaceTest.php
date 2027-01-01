<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Session;

use Middag\Framework\Privacy\Conformance\PersonalDataPlaceConformanceTestCase;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\WordPress\Exception\WpTransportException;
use Middag\WordPress\Http\Session\WpSessionsPlace;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Tests\Bus\Fixture\SqliteWpdb;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * The kit of the framework over the sessions, without a WordPress. The same kit
 * runs on a real one in `tests/Integration/Http`.
 *
 * @internal
 */
#[CoversClass(WpSessionsPlace::class)]
final class WpSessionsPlaceTest extends PersonalDataPlaceConformanceTestCase
{
    private SqliteWpdb $db;

    private mixed $before;

    private int $until = 2_000_000_000;

    protected function setUp(): void
    {
        $this->before = $GLOBALS['wpdb'] ?? null;
        $GLOBALS['wpdb'] = $this->db = new SqliteWpdb();
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->before;
    }

    #[Test]
    public function onlyTheSessionsOfThePersonInThisPluginLeaveAndNothingOfWhatIsInThem(): void
    {
        $this->store(5);
        $other = $this->row(6, 'acme', '{"v":1,"exp":2000000000}');
        $plugin = $this->row(5, 'another', '{"v":1,"exp":2000000000}');
        $setting = $this->db->add('wp_usermeta', ['user_id' => 5, 'meta_key' => 'nickname', 'meta_value' => 'Ana']);

        $items = [...$this->createPlace()->export(5)];
        self::assertSame(['session', 'valid_until'], array_keys($items[0]));
        self::assertCount(1, $items);

        self::assertSame(1, $this->createPlace()->erase(5)->erased);
        self::assertSame([$other, $plugin, $setting], $this->db->ids('wp_usermeta', 'umeta_id'));
    }

    #[Test]
    public function aRecordThatCannotBeReadIsStillThereAndIsErased(): void
    {
        $id = $this->row(5, 'acme', 'broken');

        self::assertSame([['session' => $id, 'valid_until' => null]], [...$this->createPlace()->export(5)]);
        self::assertSame(1, $this->createPlace()->erase(5)->erased);
    }

    #[Test]
    public function moreThanAPageIsReadWhole(): void
    {
        for ($i = 0; $i < 201; ++$i) {
            $this->store(5);
        }

        self::assertCount(201, [...$this->createPlace()->export(5)]);
        self::assertSame(201, $this->createPlace()->erase(5)->erased);
        self::assertSame([], $this->db->ids('wp_usermeta', 'umeta_id'));
    }

    #[Test]
    public function aTableThatDoesNotAnswerIsNotNoSession(): void
    {
        $this->db->query('DROP TABLE wp_usermeta');

        $this->expectException(WpTransportException::class);
        $this->createPlace()->erase(5);
    }

    protected function createPlace(): PersonalDataPlaceInterface
    {
        return new WpSessionsPlace(new WpComponentContext('acme', '1'));
    }

    protected function person(): int
    {
        return 5;
    }

    protected function anotherPerson(): int
    {
        return 6;
    }

    protected function personWithNoData(): int
    {
        return 7;
    }

    protected function store(int|string $person): string
    {
        $until = ++$this->until;
        $this->row((int) $person, 'acme', (string) json_encode(['v' => 1, 'exp' => $until, 'created' => 1, 'data' => ['cart' => 'private']]));

        return gmdate('Y-m-d\TH:i:sP', $until);
    }

    private function row(int $person, string $plugin, string $value): int
    {
        return $this->db->add('wp_usermeta', ['user_id' => $person, 'meta_key' => WpSessionStorage::metaKey($plugin, 'token ' . ++$this->until), 'meta_value' => $value]);
    }
}
