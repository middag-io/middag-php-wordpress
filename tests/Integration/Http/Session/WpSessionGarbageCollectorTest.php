<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Session;

use Middag\WordPress\Http\Session\WpSessionGarbageCollector;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Runtime\WpComponentContext;
use PHPUnit\Framework\Attributes\Test;
use WP_Session_Tokens;

/**
 * The sweep of a component's expired records (WP-013, "Expiry and garbage
 * collection"), over the real user meta and options tables.
 *
 * @internal
 */
final class WpSessionGarbageCollectorTest extends SessionTestCase
{
    #[Test]
    public function deletesExpiredLoggedInRowsInPages(): void
    {
        $user = self::$users['alice'];

        for ($i = 0; $i < 7; ++$i) {
            $this->row($user, self::COMPONENT, 'expired-' . $i, time() - 60);
        }

        $this->row($user, self::COMPONENT, 'live-1', time() + 3600);
        $this->row($user, self::COMPONENT, 'live-2', time() + 3600);
        add_user_meta($user, WpSessionStorage::metaKey(self::COMPONENT, 'malformed'), 'not a record');

        $pages = 0;
        $count = static function (string $sql) use (&$pages): string {
            $pages += str_contains($sql, 'umeta_id >') ? 1 : 0;

            return $sql;
        };
        add_filter('query', $count);
        $deleted = $this->collector()->collect(3);
        remove_filter('query', $count);

        self::assertSame(8, $deleted);
        self::assertGreaterThanOrEqual(4, $pages, 'ten rows in pages of three');
        $live = [WpSessionStorage::metaKey(self::COMPONENT, 'live-1'), WpSessionStorage::metaKey(self::COMPONENT, 'live-2')];
        sort($live);
        self::assertSame($live, $this->keys($user, self::COMPONENT));
    }

    #[Test]
    public function deletesExpiredAnonymousTransients(): void
    {
        $expired = $this->transient(self::COMPONENT, 'a', -10);
        $alsoExpired = $this->transient(self::COMPONENT, 'b', -10);
        $live = $this->transient(self::COMPONENT, 'c', 3600);

        self::assertSame(2, $this->collector()->collect());
        self::assertFalse($this->optionExists('_transient_' . $expired));
        self::assertFalse($this->optionExists('_transient_timeout_' . $alsoExpired));
        self::assertTrue($this->optionExists('_transient_' . $live));
    }

    #[Test]
    public function doesNothingForTransientsUnderAnExternalCache(): void
    {
        $expired = $this->transient(self::COMPONENT, 'external', -10);
        $this->row(self::$users['alice'], self::COMPONENT, 'external', time() - 60);
        wp_using_ext_object_cache(true);

        $queries = 0;
        $count = static function (string $sql) use (&$queries): string {
            $queries += str_contains($sql, 'option_id >') ? 1 : 0;

            return $sql;
        };
        add_filter('query', $count);

        try {
            self::assertSame(1, $this->collector()->collect(), 'only the logged-in row');
            self::assertSame(0, $queries, 'the options table is not read for transients');
        } finally {
            remove_filter('query', $count);
            // The suite's WordPress has no object cache drop-in.
            wp_using_ext_object_cache(false);
        }

        self::assertTrue($this->optionExists('_transient_' . $expired));
        delete_transient($expired);
    }

    #[Test]
    public function neverTouchesAnotherComponent(): void
    {
        $this->row(self::$users['bob'], 'session-other', 'theirs', time() - 60);
        $theirs = $this->transient('session-other', 'theirs', -10);
        $this->row(self::$users['bob'], self::COMPONENT, 'ours', time() - 60);
        update_user_meta(self::$users['bob'], '_middaglib_session_unrelated', 'kept');

        self::assertSame(1, $this->collector()->collect());
        self::assertSame([WpSessionStorage::metaKey('session-other', 'theirs')], $this->keys(self::$users['bob'], 'session-other'));
        self::assertTrue($this->optionExists('_transient_' . $theirs));
        self::assertSame('kept', get_user_meta(self::$users['bob'], '_middaglib_session_unrelated', true));

        self::assertSame(2, (new WpSessionGarbageCollector(new WpComponentContext('session-other', '1.0.0')))->collect());
    }

    #[Test]
    public function theUninstallTakesEverySessionOfTheComponentInPagesAndNoOther(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $this->row(self::$users['alice'], self::COMPONENT, 'live-' . $i, time() + 3600);
            $mine[] = $this->transient(self::COMPONENT, 'live' . $i, 3600);
        }

        $this->row(self::$users['alice'], 'session-other', 'theirs', time() + 3600);
        $theirs = $this->transient('session-other', 'theirs', 3600);

        self::assertSame(10, $this->collector()->removeAll(2));
        self::assertSame([], $this->keys(self::$users['alice'], self::COMPONENT));
        self::assertSame([], array_values(array_filter($mine, fn (string $name): bool => $this->optionExists('_transient_' . $name) || $this->optionExists('_transient_timeout_' . $name))));
        self::assertCount(1, $this->keys(self::$users['alice'], 'session-other'));
        self::assertTrue($this->optionExists('_transient_' . $theirs));

        (new WpSessionGarbageCollector(new WpComponentContext('session-other', '1.0.0')))->removeAll();
    }

    #[Test]
    public function aRowOfASessionEndedInBulkGoesOnceItsTokenExpiryPasses(): void
    {
        $user = self::$users['bob'];
        $manager = WP_Session_Tokens::get_instance($user);
        $token = $manager->create(time() + 3600);
        $this->row($user, self::COMPONENT, $token, time() + 3600);
        $key = WpSessionStorage::metaKey(self::COMPONENT, $token);

        // WordPress keeps only a hash of each token, so the sweep cannot tell
        // which rows belong to the tokens it ended: the row waits for its exp.
        $manager->destroy_all();
        self::assertSame(0, $this->collector()->collect());
        self::assertContains($key, $this->keys($user, self::COMPONENT));

        update_user_meta($user, $key, wp_slash((string) json_encode(['v' => 1, 'exp' => time() - 1, 'created' => time() - 100, 'data' => []])));
        self::assertSame(1, $this->collector()->collect());
        self::assertNotContains($key, $this->keys($user, self::COMPONENT));
    }

    #[Test]
    public function hookNameCarriesTheComponent(): void
    {
        self::assertSame('middaglib_session_gc_session-test', $this->collector()->hook());
        self::assertSame('middaglib_session_gc_session-test', WpSessionGarbageCollector::hookFor(self::COMPONENT));
        self::assertNotSame($this->collector()->hook(), WpSessionGarbageCollector::hookFor('session-other'));
    }

    private function collector(): WpSessionGarbageCollector
    {
        return new WpSessionGarbageCollector(new WpComponentContext(self::COMPONENT, '1.0.0'));
    }

    private function row(int $user, string $component, string $token, int $expires): void
    {
        add_user_meta($user, WpSessionStorage::metaKey($component, $token), wp_slash((string) json_encode(['v' => 1, 'exp' => $expires, 'created' => time() - 100, 'data' => []])));
    }

    private function transient(string $component, string $id, int $timeout): string
    {
        global $wpdb;

        // The two rows WordPress writes for a transient without an external cache.
        $name = WpSessionStorage::transientName($component, str_pad($id, 40, '0'));
        $wpdb->replace($wpdb->options, ['option_name' => '_transient_' . $name, 'option_value' => '{"v":1}', 'autoload' => 'off']);
        $wpdb->replace($wpdb->options, ['option_name' => '_transient_timeout_' . $name, 'option_value' => (string) (time() + $timeout), 'autoload' => 'off']);
        wp_cache_flush();

        return $name;
    }

    /**
     * @return list<string>
     */
    private function keys(int $user, string $component): array
    {
        global $wpdb;

        $keys = $wpdb->get_col($wpdb->prepare("SELECT meta_key FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key LIKE %s ORDER BY meta_key", $user, $wpdb->esc_like('_middaglib_session_' . WpSessionStorage::componentHash($component) . '_') . '%'));

        return array_values(array_map(strval(...), $keys));
    }

    private function optionExists(string $name): bool
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", $name)) === '1';
    }
}
