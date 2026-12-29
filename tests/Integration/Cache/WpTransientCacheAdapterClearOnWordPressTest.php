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
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * clear() on the transient backend of a real WordPress: the garbage
 * collection of the old rows never deletes a namespace-version row and goes
 * through WordPress, so its options cache never serves a deleted row.
 *
 * @internal
 */
final class WpTransientCacheAdapterClearOnWordPressTest extends TestCase
{
    private const string GROUP = 'acme_clear_wp';

    private ?bool $external = null;

    protected function setUp(): void
    {
        $this->external = wp_using_ext_object_cache(false);
        $this->purgeGroup();
    }

    protected function tearDown(): void
    {
        $this->purgeGroup();
        wp_using_ext_object_cache($this->external);
    }

    #[Test]
    public function aFirstClearKeepsTheVersionItSaved(): void
    {
        // No version stored yet: clear() saves one.
        self::assertTrue((new WpObjectCacheAdapter(self::GROUP))->clear());

        self::assertNotFalse(get_transient(self::GROUP . '_:'), 'clear() deleted the namespace version it saved.');
        self::assertContains('_transient_' . self::GROUP . '_:', $this->storedNames());
        self::assertContains('_transient_timeout_' . self::GROUP . '_:', $this->storedNames());
    }

    #[Test]
    public function aClearAfterAFirstClearHidesOldKeys(): void
    {
        self::assertTrue((new WpObjectCacheAdapter(self::GROUP))->clear());

        $pool = new WpObjectCacheAdapter(self::GROUP);
        self::assertTrue($pool->save($pool->getItem('k')->set('old')));
        self::assertTrue($pool->hasItem('k'));

        self::assertTrue($pool->clear());

        self::assertFalse($pool->hasItem('k'), 'clear() left an old key readable.');
        self::assertFalse((new WpObjectCacheAdapter(self::GROUP))->hasItem('k'), 'clear() did not reach another instance.');
    }

    #[Test]
    public function whatWasClearedHasALifetimeAndGoesWithTheDailyTaskOfWordPress(): void
    {
        $pool = new WpObjectCacheAdapter(self::GROUP);
        self::assertTrue($pool->save($pool->getItem('k')->set('old')));
        $old = array_values(array_filter($this->storedNames(), static fn (string $name): bool => !str_contains($name, self::GROUP . '_:')));
        self::assertCount(2, $old, 'the value and its timeout');

        self::assertTrue($pool->clear());
        self::assertFalse($pool->hasItem('k'));

        // The day comes.
        $this->db()->query($this->db()->prepare(sprintf('UPDATE %s SET option_value = %%d WHERE option_name IN (%%s, %%s) AND option_name LIKE %%s', $this->db()->options), time() - 1, $old[0], $old[1], $this->db()->esc_like('_transient_timeout_') . '%'));
        delete_expired_transients(true);

        self::assertSame([], array_values(array_intersect($old, $this->storedNames())));
    }

    #[Test]
    public function clearingOneNamespaceKeepsTheVersionOfAnother(): void
    {
        $other = new WpObjectCacheAdapter(self::GROUP, 'other');
        self::assertTrue($other->save($other->getItem('k')->set('kept')));

        // The root namespace has no stored version, and gets one.
        self::assertTrue((new WpObjectCacheAdapter(self::GROUP))->clear());

        self::assertContains('_transient_' . self::GROUP . '_:other:', $this->storedNames());
    }

    /**
     * Every option name of the group, read from the database, not the cache.
     *
     * @return list<string>
     */
    private function storedNames(): array
    {
        $db = $this->db();
        $like = '%' . $db->esc_like('_transient_') . '%' . $db->esc_like(self::GROUP . '_') . '%';

        // @var list<string>
        return $db->get_col($db->prepare(sprintf('SELECT option_name FROM %s WHERE option_name LIKE %%s', $db->options), $like));
    }

    private function purgeGroup(): void
    {
        foreach ($this->storedNames() as $name) {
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
