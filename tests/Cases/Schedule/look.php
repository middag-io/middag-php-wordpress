<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// A process of the site that wakes up at the time of the case, and looks:
// php look.php <plugin folder> [<command> <who asks>]
//
// The time comes from libfaketime, which the adapter puts in the environment.

use Middag\WordPress\Bus\MessengerConsole;
use Middag\WordPress\Tests\Cases\Host\ActionQueue;
use Middag\WordPress\Tests\Cases\Host\CaseKernel;
use Middag\WordPress\Tests\Cases\Host\HostedApplication;
use Middag\WordPress\Tests\Cases\Host\Plugin;
use Symfony\Component\Console\Output\StreamOutput;

require __DIR__ . '/../Host/autoload.php';

require __DIR__ . '/../Host/load.php';

// The classes are the ones of the plugin, which a case may have changed.
spl_autoload_register(static function (string $class) use ($argv): void {
    $file = $argv[1] . '/src/' . substr((string) strrchr($class, '\\'), 1) . '.php';

    if (str_starts_with($class, 'Middag\Framework\Tests\Cases\Schedule\App\src\\') && !str_ends_with($class, '\Runs') && is_file($file)) {
        require $file;
    }
}, prepend: true);

ini_set('log_errors', '1');
ini_set('error_log', getenv('CASE_RUN') . '.log');
new HostedApplication($argv[1], ['version' => @file_get_contents("{$argv[1]}/version") ?: '1.0.0'], new Plugin('', entries: [MessengerConsole::class], wire: static function (CaseKernel $kernel): void {
    $kernel->hook('action_scheduler_queue_runner_concurrent_batches', static fn (): int => 10);
}));

if (isset($argv[2])) {
    exit(CaseKernel::get(MessengerConsole::class)->run(['middag:recurring:run', $argv[2], '--by=' . $argv[3]], new StreamOutput(STDOUT)));
}

ActionQueue::work();
