<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Bus;

use Middag\Framework\Bus\Conformance\RecurringTurnStoreConformanceTestCase;
use Middag\Framework\Bus\Contract\RecurringTurnStoreInterface;
use Middag\WordPress\Bus\WpRecurringTurnStore;

/**
 * WP-010, rule 28: the turn of a queued run, in the options of a real WordPress.
 *
 * @internal
 */
final class WpRecurringTurnStoreConformanceTest extends RecurringTurnStoreConformanceTestCase
{
    protected function setUp(): void
    {
        WpRecurringTurnStore::clear('acme');
    }

    protected function tearDown(): void
    {
        WpRecurringTurnStore::clear('acme');
    }

    protected function createStore(): RecurringTurnStoreInterface
    {
        return new WpRecurringTurnStore('acme');
    }
}
