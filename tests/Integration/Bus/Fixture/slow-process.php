<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// One process of a site with the plugin of SlowQueueKernel. The argument says what
// it does:
// - tick: the scheduler of the host reaches the time of the recurring command;
// - work: the queue runner takes the pending messages of the plugin;
// - clean: the cleaner of Action Scheduler marks a run past its time as lost.

use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Bus\WpRecurringScheduler;
use Middag\WordPress\Tests\Integration\Bus\Fixture\SlowQueueKernel;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';
ini_set('error_log', '');

define('WP_USE_THEMES', false);

require rtrim((string) getenv('WORDPRESS_DIR'), '/') . '/wp-load.php';

SlowQueueKernel::init();
SlowQueueKernel::container();

if ($argv[1] === 'tick') {
    $prefix = SlowQueueKernel::COMPONENT . WpRecurringScheduler::INFIX;
    do_action($prefix . WpRecurringScheduler::RECONCILE);

    foreach (_get_cron_array() as $hooks) {
        foreach ($hooks as $hook => $events) {
            if (str_starts_with((string) $hook, $prefix) && $hook !== $prefix . WpRecurringScheduler::RECONCILE) {
                foreach ($events as $event) {
                    do_action_ref_array((string) $hook, $event['args']);
                }
            }
        }
    }
} elseif ($argv[1] === 'work') {
    $hook = WpMessengerHooks::hookFor(SlowQueueKernel::COMPONENT);

    foreach (as_get_scheduled_actions(['hook' => $hook, 'group' => SlowQueueKernel::COMPONENT, 'status' => 'pending'], 'ids') as $id) {
        ActionScheduler_QueueRunner::instance()->process_action((int) $id, 'integration');
    }
} else {
    (new ActionScheduler_QueueCleaner(ActionScheduler::store()))->mark_failures(300);
}
