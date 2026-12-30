<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\WordPress\Runtime\WpDumpDirectoryProbe;
use Middag\WordPress\Runtime\WpPrivateDirectory;
use Middag\WordPress\Tests\Cases\Host\FrameworkCases;

// A new WordPress for each process: its database, its uploads and its temporary folder, which go away at the end.

require_once __DIR__ . '/autoload.php';

foreach (['WORDPRESS_DIR', 'WORDPRESS_DB_HOST', 'WORDPRESS_DB_USER', 'WORDPRESS_DB_PASSWORD'] as $name) {
    if (getenv($name) === false) {
        throw new RuntimeException("Say {$name}. README.md has the four.");
    }
}

(static function (): void {
    $name = 'proof_' . bin2hex(random_bytes(6));
    $uploads = dirname((string) getenv('WORDPRESS_DIR')) . "/uploads-{$name}";
    [$host, $port] = explode(':', getenv('WORDPRESS_DB_HOST') . ':3306');
    $server = new PDO("mysql:host={$host};port={$port}", (string) getenv('WORDPRESS_DB_USER'), (string) getenv('WORDPRESS_DB_PASSWORD'));
    $server->exec("CREATE DATABASE {$name} CHARACTER SET utf8mb4");
    mkdir($uploads);
    // The library leaves marks in the temporary folder, and other processes read them.
    $temporary = dirname((string) getenv('WORDPRESS_DIR')) . "/temporary-{$name}";
    mkdir($temporary);
    putenv("TMPDIR={$temporary}");
    if (sys_get_temp_dir() !== $temporary) {
        throw new RuntimeException('PHP had already chosen the temporary folder of the system.');
    }
    putenv("CASES_DB_NAME={$name}");
    putenv("CASES_UPLOADS={$uploads}");
    $process = getmypid();
    register_shutdown_function(static function () use ($server, $name, $uploads, $temporary, $process): void {
        if (getmypid() === $process) {
            $server->exec("DROP DATABASE {$name}");
            exec('rm -rf ' . escapeshellarg($uploads) . ' ' . escapeshellarg($temporary));
        }
    });
    // The library keeps no file and no container there, so some cases would fail with no reason to read.
    if (WpPrivateDirectory::isUnder((string) realpath($uploads), (new WpDumpDirectoryProbe())->temporaryDirectories())) {
        throw new RuntimeException('WORDPRESS_DIR is under a temporary folder of the system. README.md says why it cannot be.');
    }
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/install.php') . ' 2>&1', $output, $code);
    if ($code !== 0) {
        throw new RuntimeException("WordPress was not installed:\n" . implode("\n", $output));
    }
})();

// The functions of PHP that the cases replace, and the autoload for the processes that they start.
putenv('CASES_AUTOLOAD=' . __DIR__ . '/autoload.php');

require FrameworkCases::folder() . '/bootstrap.php';

// WordPress reads its environment once in each process, and again with this. The cases change it.
define('WP_RUN_CORE_TESTS', true);

require __DIR__ . '/name-server.php';

require __DIR__ . '/load.php';
