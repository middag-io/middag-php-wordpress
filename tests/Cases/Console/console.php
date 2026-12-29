<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// What `wp <plugin> ...` runs, in a process of its own:
// php console.php <folder of the plugin> <command> [arguments]

use Middag\WordPress\Bus\MessengerConsole;
use Middag\WordPress\Tests\Cases\Console\ConsoleAdapter;
use Middag\WordPress\Tests\Cases\Host\CaseKernel;
use Middag\WordPress\Tests\Cases\Host\HostedApplication;
use Middag\WordPress\Tests\Cases\Host\Site;
use Symfony\Component\Console\Output\ConsoleOutput;

require __DIR__ . '/../Host/autoload.php';

require __DIR__ . '/../Host/load.php';

new HostedApplication($argv[1], ConsoleAdapter::options(), ConsoleAdapter::plugin());
$table = Site::database()->prefix . 'proof_messenger_failures';

if (getenv('CASE_DOWN') === 'database') {
    Site::database()->suppress_errors();
    Site::database()->query("RENAME TABLE {$table} TO away");
}

$code = CaseKernel::get(MessengerConsole::class)->run(array_slice($argv, 2), new ConsoleOutput());
if (getenv('CASE_DOWN') === 'database') {
    Site::database()->query("RENAME TABLE away TO {$table}");
}

exit($code);
