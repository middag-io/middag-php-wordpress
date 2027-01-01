<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// One process of a site with the plugin of SlowQueueKernel. The argument says what
// it does:
// - tick: the scheduler of the host reaches the time of the recurring command;
// - work: the queue runner takes the pending messages of the plugin;
// - cron: `wp-cron.php`, as a visit calls it. It loads the site, says `ready`, and
//   waits for the file `gun`, so two of them have read the same events;
// - repeat: a person repeats every failed message, one call for each, and reads the code;
// - clean: the cleaner of Action Scheduler marks a run past its time as lost.

use Middag\WordPress\Bus\MessengerConsole;
use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Bus\WpRecurringScheduler;
use Middag\WordPress\Tests\Integration\Bus\Fixture\SlowQueueKernel;
use Symfony\Component\Console\Output\StreamOutput;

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

if (getenv('TURN_WITHOUT_ACTION_SCHEDULER') === '1') {
    // The loader of Action Scheduler is a must-use plugin of the tree.
    define('WPMU_PLUGIN_DIR', __DIR__ . '/no-mu-plugins');
}

require rtrim((string) getenv('WORDPRESS_DIR'), '/') . '/wp-load.php';

// Another plugin of the site, whose event takes long.
add_action('other_plugin_long', static function (): void {
    $directory = (string) getenv('TURN_DIR');
    touch($directory . '/started-' . getmypid());

    for ($i = 0; $i < 600 && !is_file($directory . '/go'); ++$i) {
        usleep(50_000);
        clearstatcache();
    }
});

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
} elseif ($argv[1] === 'cron') {
    $directory = (string) getenv('TURN_DIR');
    // Both see no other `wp-cron.php`: the lock of WordPress is read and then written.
    get_transient('doing_cron');
    touch($directory . '/ready-' . getmypid());

    for ($i = 0; $i < 600 && !is_file($directory . '/gun'); ++$i) {
        usleep(10_000);
        clearstatcache();
    }

    require ABSPATH . 'wp-cron.php';
} elseif ($argv[1] === 'repeat') {
    foreach ($wpdb->get_col("SELECT id FROM {$wpdb->prefix}slow_it_messenger_failures") as $id) {
        $code = SlowQueueKernel::container()->get(MessengerConsole::class)->run(['retry', (string) $id, '--force'], new StreamOutput(STDOUT));
        echo "The code of {$id} is {$code}.\n";
    }
} else {
    (new ActionScheduler_QueueCleaner(ActionScheduler::store()))->mark_failures(300);
}
