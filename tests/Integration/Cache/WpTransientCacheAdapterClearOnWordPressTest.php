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
 * clear() on the transient backend of a real WordPress: the garbage
 * collection of the old rows never deletes a namespace-version row and goes
 * through WordPress, so its options cache never serves a deleted row.
 *
 * @internal
 */
#[CoversClass(WpObjectCacheAdapter::class)]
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
        // No version stored yet: clear() saves one and collects the whole group.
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
    public function theClearedRowsLeaveTheDatabaseAndTheOptionsCache(): void
    {
        $pool = new WpObjectCacheAdapter(self::GROUP);
        self::assertTrue($pool->save($pool->getItem('k')->set('old')));

        $before = $this->storedNames();
        $value = array_values(array_filter(
            $before,
            static fn (string $name): bool => !str_starts_with($name, '_transient_' . self::GROUP . '_:')
                && !str_starts_with($name, '_transient_timeout_'),
        ));
        self::assertCount(1, $value);
        $transient = substr($value[0], strlen('_transient_'));
        // Load the row into the options cache, as a read in the same request does.
        self::assertNotFalse(get_option($value[0]));

        self::assertTrue($pool->clear());

        self::assertNotContains($value[0], $this->storedNames());
        self::assertNotContains('_transient_timeout_' . $transient, $this->storedNames());
        self::assertFalse(get_option($value[0]), 'The options cache still serves a cleared row.');
        self::assertFalse(get_transient($transient));
    }

    #[Test]
    public function clearingOneNamespaceKeepsTheVersionOfAnother(): void
    {
        $other = new WpObjectCacheAdapter(self::GROUP, 'other');
        self::assertTrue($other->save($other->getItem('k')->set('kept')));

        // The root namespace collects every row of the group but the versions.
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
