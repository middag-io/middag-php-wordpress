<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Bus;

use Middag\Framework\Bus\Conformance\RecurringTurnStoreConformanceTestCase;
use Middag\Framework\Bus\Contract\RecurringTurnStoreInterface;
use Middag\WordPress\Bus\WpRecurringTurnStore;
use Middag\WordPress\Exception\WpTransportException;
use Middag\WordPress\Tests\Integration\EndsAConnection;
use PHPUnit\Framework\Attributes\Test;
use wpdb;

/**
 * WP-010, rule 28: the turn of a queued run, in the options of a real WordPress.
 *
 * @internal
 */
final class WpRecurringTurnStoreConformanceTest extends RecurringTurnStoreConformanceTestCase
{
    use EndsAConnection;

    protected function setUp(): void
    {
        WpRecurringTurnStore::clear('acme');
    }

    protected function tearDown(): void
    {
        WpRecurringTurnStore::clear('acme');
    }

    #[Test]
    public function noPageLoadsIt(): void
    {
        self::assertTrue($this->createStore()->swap('same', null, 'one'));
        wp_cache_delete('alloptions', 'options');

        self::assertArrayNotHasKey('acme_recurring_turn_same', wp_load_alloptions());
    }

    #[Test]
    public function itAnswersWhatAnotherProcessWroteAndNotWhatThisOneRead(): void
    {
        global $wpdb;

        $store = $this->createStore();
        self::assertFalse(get_option('acme_recurring_turn_same'), 'WordPress remembers that it is not there');
        $process = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $process->insert($wpdb->options, ['option_name' => 'acme_recurring_turn_same', 'option_value' => 'one', 'autoload' => 'no']);
        self::assertFalse(get_option('acme_recurring_turn_same'), 'and would go on saying so');

        self::assertSame('one', $store->get('same'));
        self::assertFalse($store->swap('same', null, 'two'));

        wp_cache_delete('notoptions', 'options');
        self::assertSame('one', get_option('acme_recurring_turn_same'));
        $process->update($wpdb->options, ['option_value' => 'three'], ['option_name' => 'acme_recurring_turn_same']);

        self::assertFalse($store->swap('same', 'one', 'two'));
        self::assertTrue($store->swap('same', 'three', null));
        self::endConnection($process);
    }

    /** Nobody has the turn, and nobody knows who has it, are two answers. */
    #[Test]
    public function aDatabaseThatDoesNotAnswerIsNotAFreeTurn(): void
    {
        global $wpdb;

        $store = $this->createStore();
        $table = $wpdb->options;
        $suppressed = $wpdb->suppress_errors(true);
        $refused = [];

        try {
            $wpdb->options = $table . '_that_is_not_there';

            foreach ([static fn (): ?string => $store->get('same'), static fn (): bool => $store->swap('same', null, 'one'), static fn (): bool => $store->swap('same', 'one', 'two'), static fn (): bool => $store->swap('same', 'one', null)] as $ask) {
                try {
                    $refused[] = $ask();
                } catch (WpTransportException $exception) {
                    $refused[] = $exception::class;
                }
            }
        } finally {
            $wpdb->options = $table;
            $wpdb->suppress_errors($suppressed);
        }

        self::assertSame(array_fill(0, 4, WpTransportException::class), $refused);
    }

    protected function createStore(): RecurringTurnStoreInterface
    {
        return new WpRecurringTurnStore('acme');
    }
}
