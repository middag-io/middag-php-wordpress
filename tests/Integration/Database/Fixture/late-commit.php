<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\Framework\Cache\Internal\GuardedPool;
use Middag\Framework\Cache\Internal\OpenTransaction;
use Middag\Framework\Database\AfterCommitQueue;
use Middag\WordPress\Database\AfterCommit;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;

// php late-commit.php <directory> <table> <when>: one request where other code
// opens a transaction, our work changes a price and clears it, another request
// puts the old one back, and the other code commits `before` the end, in the
// `hook` shutdown, in a `function` of the end of the process, or `never`.

require dirname(__DIR__, 4) . '/vendor/autoload.php';

[, $directory, $table, $when] = $argv;
$_SERVER += ['HTTP_HOST' => 'localhost', 'SERVER_NAME' => 'localhost', 'SERVER_PROTOCOL' => 'HTTP/1.1', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/'];
define('WP_USE_THEMES', false);

require rtrim((string) getenv('WORDPRESS_DIR'), '/') . '/wp-load.php';

global $wpdb;

$cache = GuardedPool::over(new FilesystemAdapter('', 0, $directory), transaction: new OpenTransaction(static fn (): AfterCommitQueue => AfterCommit::queue($wpdb)));
$commit = static fn (): mixed => $wpdb->query('COMMIT');

if ($when === 'hook') {
    add_action('shutdown', $commit, PHP_INT_MAX);
}

$wpdb->query('START TRANSACTION');
(new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'late_')))->transaction(static function (WpdbConnectionAdapter $connection) use ($cache, $table): void {
    $connection->execute("UPDATE {$table} SET price = 'new'");
    $cache->deleteItem('price');
});

$other = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$read = static fn (): string => GuardedPool::over(new FilesystemAdapter('', 0, $directory))->get('price', static fn (): string => (string) $other->get_var("SELECT price FROM {$table}"));
echo 'another request read ', $read(), "\n";

if ($when === 'function') {
    register_shutdown_function(static function () use ($read, $commit): void {
        // After the last hook of WordPress: the old one comes back once more.
        echo 'and once more ', $read(), "\n";
        $commit();
    });
}

if ($when === 'before') {
    $commit();
}
