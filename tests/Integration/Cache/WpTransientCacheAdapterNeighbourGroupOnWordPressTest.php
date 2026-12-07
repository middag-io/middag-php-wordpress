<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Cache;

use Middag\WordPress\Cache\WpObjectCacheAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * clear() of one group on the transient backend of a real WordPress never
 * deletes the transients of a group whose name starts with it ("acme" and
 * "acme_shop", the groups of the products "acme" and "acme-shop"), whether
 * the cleared group has a stored namespace version or not.
 *
 * @internal
 */
#[CoversClass(WpObjectCacheAdapter::class)]
final class WpTransientCacheAdapterNeighbourGroupOnWordPressTest extends TestCase
{
    private const string GROUP = 'acme';

    private const string NEIGHBOUR = 'acme_shop';

    private ?bool $external = null;

    protected function setUp(): void
    {
        $this->external = wp_using_ext_object_cache(false);
        $this->purge();
    }

    protected function tearDown(): void
    {
        $this->purge();
        wp_using_ext_object_cache($this->external);
    }

    #[Test]
    public function anUnversionedClearKeepsTheNeighbourGroup(): void
    {
        $shop = new WpObjectCacheAdapter(self::NEIGHBOUR);
        self::assertTrue($shop->save($shop->getItem('k')->set('kept')));
        $before = $this->neighbourNames();
        self::assertNotSame([], $before);
        // The cleared group has no stored version yet.
        self::assertFalse(get_transient(self::GROUP . '_:'));

        self::assertTrue((new WpObjectCacheAdapter(self::GROUP))->clear());

        self::assertSame($before, $this->neighbourNames(), 'clear() of acme deleted rows of acme_shop.');
        self::assertSame('kept', (new WpObjectCacheAdapter(self::NEIGHBOUR))->getItem('k')->get());
    }

    #[Test]
    public function aVersionedClearKeepsTheNeighbourGroupAndCollectsItsOwnRows(): void
    {
        $acme = new WpObjectCacheAdapter(self::GROUP);
        self::assertTrue($acme->save($acme->getItem('k')->set('old')));
        $shop = new WpObjectCacheAdapter(self::NEIGHBOUR);
        self::assertTrue($shop->save($shop->getItem('k')->set('kept')));
        $before = $this->neighbourNames();
        $own = $this->ownDataNames();
        self::assertCount(2, $own, 'The value and timeout rows of acme.');

        // A new instance reads the stored version, as the next request does.
        self::assertTrue((new WpObjectCacheAdapter(self::GROUP))->clear());

        self::assertSame($before, $this->neighbourNames(), 'clear() of acme deleted rows of acme_shop.');
        self::assertSame('kept', (new WpObjectCacheAdapter(self::NEIGHBOUR))->getItem('k')->get());
        self::assertSame([], array_values(array_intersect($own, $this->ownDataNames())), 'clear() left the old rows of acme.');
        self::assertFalse((new WpObjectCacheAdapter(self::GROUP))->hasItem('k'));
    }

    /**
     * The rows of acme_shop, read from the database.
     *
     * @return list<string>
     */
    private function neighbourNames(): array
    {
        $names = array_values(array_filter(
            $this->names(),
            static fn (string $name): bool => str_starts_with($name, '_transient_' . self::NEIGHBOUR . '_')
                || str_starts_with($name, '_transient_timeout_' . self::NEIGHBOUR . '_'),
        ));
        sort($names);

        return $names;
    }

    /**
     * The data rows of acme, version rows left out.
     *
     * @return list<string>
     */
    private function ownDataNames(): array
    {
        return array_values(array_filter(
            $this->names(),
            static fn (string $name): bool => (str_starts_with($name, '_transient_' . self::GROUP . '_')
                || str_starts_with($name, '_transient_timeout_' . self::GROUP . '_'))
                && !str_starts_with($name, '_transient_' . self::NEIGHBOUR . '_')
                && !str_starts_with($name, '_transient_timeout_' . self::NEIGHBOUR . '_')
                && !str_starts_with($name, '_transient_' . self::GROUP . '_:')
                && !str_starts_with($name, '_transient_timeout_' . self::GROUP . '_:'),
        ));
    }

    /**
     * Every transient option name of both groups.
     *
     * @return list<string>
     */
    private function names(): array
    {
        $db = $this->db();

        // @var list<string>
        return $db->get_col($db->prepare(
            sprintf('SELECT option_name FROM %s WHERE option_name LIKE %%s OR option_name LIKE %%s', $db->options),
            $db->esc_like('_transient_' . self::GROUP . '_') . '%',
            $db->esc_like('_transient_timeout_' . self::GROUP . '_') . '%',
        ));
    }

    private function purge(): void
    {
        foreach ($this->names() as $name) {
            delete_option($name);
        }
    }

    private function db(): wpdb
    {
        global $wpdb;
        self::assertInstanceOf(wpdb::class, $wpdb);

        return $wpdb;
    }
}
