<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Database;

use Middag\Framework\Database\AfterCommitQueue;
use Middag\WordPress\Logging\LoggerWithoutContainer;
use wpdb;

/**
 * The framework's list of the open boundaries of a connection, one for each
 * `$wpdb`: {@see WpdbConnectionAdapter} tells it how each boundary ends, also one of
 * another plugin (see its `listen()`). The
 * cache of the framework reads it, and keeps nothing of an open transaction.
 *
 * It is one per connection, and not one per plugin: a plugin that writes to its
 * cache inside the boundary of another one is in the same transaction.
 *
 * The work of an application goes by {@see WpTransactionManager::afterCommit()},
 * whose list is on the `$wpdb` object itself.
 *
 * @internal
 */
final class AfterCommit
{
    /**
     * The property of the `$wpdb` object that holds the lists, by the name of
     * their class: a plugin that renames the classes of its copy of the
     * framework has a list of its own.
     */
    private const string PROPERTY = 'middaglib_after_commit_queues';

    public static function queue(wpdb $wpdb): AfterCommitQueue
    {
        $known = $wpdb->{self::PROPERTY} ?? null;
        $known = \is_array($known) ? $known : [];
        $queue = $known[AfterCommitQueue::class] ?? null;

        if (!$queue instanceof AfterCommitQueue) {
            $queue = new AfterCommitQueue(LoggerWithoutContainer::create());
            // @phpstan-ignore property.notFound (wpdb is #[AllowDynamicProperties]: the list lives on the connection)
            $wpdb->{self::PROPERTY} = [AfterCommitQueue::class => $queue] + $known;
        }

        return $queue;
    }
}
