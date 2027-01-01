<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http;

use Middag\Framework\Privacy\Conformance\PersonalDataPlaceConformanceTestCase;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\WordPress\Http\Session\WpSessionsPlace;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Runtime\WpComponentContext;
use PHPUnit\Framework\Attributes\Test;

/**
 * The personal data kit of the framework over the sessions of a plugin, on a real
 * database.
 *
 * @internal
 */
final class WpSessionsPlaceConformanceTest extends PersonalDataPlaceConformanceTestCase
{
    private const string COMPONENT = 'personal';

    /** @var list<int> */
    private array $people = [];

    private int $until = 2_000_000_000;

    protected function setUp(): void
    {
        foreach (['one', 'two', 'three'] as $name) {
            $this->people[] = (int) wp_insert_user(['user_login' => 'sessions-' . $name, 'user_pass' => wp_generate_password(), 'user_email' => 'sessions-' . $name . '@example.org']);
        }
    }

    protected function tearDown(): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';

        foreach ($this->people as $id) {
            wp_delete_user($id);
        }

        $this->people = [];
    }

    #[Test]
    public function nothingOfWhatIsInTheSessionLeavesAndTheOneOfAnotherPluginStays(): void
    {
        $this->store($this->person());
        update_user_meta($this->person(), WpSessionStorage::metaKey('another', 'token'), '{"v":1,"exp":2000000000,"created":1,"data":{}}');

        $items = iterator_to_array($this->createPlace()->export($this->person()), false);

        self::assertCount(1, $items);
        self::assertSame(['session', 'valid_until'], array_keys($items[0]));
        self::assertSame(1, $this->createPlace()->erase($this->person())->erased);
        self::assertNotSame('', get_user_meta($this->person(), WpSessionStorage::metaKey('another', 'token'), true));
    }

    protected function createPlace(): PersonalDataPlaceInterface
    {
        return new WpSessionsPlace(new WpComponentContext(self::COMPONENT, '1'));
    }

    protected function person(): int
    {
        return $this->people[0];
    }

    protected function anotherPerson(): int
    {
        return $this->people[1];
    }

    protected function personWithNoData(): int
    {
        return $this->people[2];
    }

    protected function store(int|string $person): string
    {
        $until = ++$this->until;
        update_user_meta((int) $person, WpSessionStorage::metaKey(self::COMPONENT, 'token ' . $until), json_encode(['v' => 1, 'exp' => $until, 'created' => 1, 'data' => ['cart' => 'private']], JSON_THROW_ON_ERROR));

        return gmdate('Y-m-d\TH:i:sP', $until);
    }
}
