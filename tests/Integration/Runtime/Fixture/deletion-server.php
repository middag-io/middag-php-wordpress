<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The router of `php -S` for DeletionWhileSavingTest and AnotherFormatOverHttpTest: the
// WordPress of WORDPRESS_DIR, with the administrator signed in. With `?saving=1`
// another plugin has a transaction open when WordPress starts to delete one, and
// with `?saving=direct` it opened it straight through `$wpdb`.
// With `?format=older` or `?format=unreadable` another plugin keeps the
// transactions in a format that this version does not know, and a plugin starts.
// With `?plugins=First,Next` two plugins start in that order, each with its own copy
// of the library (COPIES), and nobody uses the database.
// `/nonce?of=<action>` answers with the nonce of a form.

use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Tests\Integration\Database\Fixture\AcmeTransactionKernel;
use Middag\WordPress\Tests\Integration\Database\Fixture\RenamedCopies;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$wordpressDir = rtrim((string) getenv('WORDPRESS_DIR'), '/');
$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
$address = static fn (): string => 'http://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
$saving = $_GET['saving'] ?? null;

define('FS_METHOD', 'direct');

// The administrator has no cookie here.
function auth_redirect(): void {}

$GLOBALS['wp_filter'] = [
    'pre_option_home' => [10 => [['function' => $address, 'accepted_args' => 0]]],
    'pre_option_siteurl' => [10 => [['function' => $address, 'accepted_args' => 0]]],
    'determine_current_user' => [99 => [['function' => static fn (): int => 1, 'accepted_args' => 0]]],
    // The administration asks WordPress.org for updates, which the tests do not reach.
    'pre_http_request' => [10 => [['function' => static fn (): array => ['headers' => [], 'body' => '', 'response' => ['code' => 503, 'message' => ''], 'cookies' => [], 'filename' => null], 'accepted_args' => 0]]],
    'plugins_loaded' => [10 => [['function' => static function (): void {
        global $wpdb;

        if (isset($_GET['plugins'])) {
            RenamedCopies::load((string) getenv('COPIES'));

            foreach (explode(',', (string) $_GET['plugins']) as $copy) {
                $kernel = sprintf('%s\Middag\WordPress\Tests\Integration\Database\Fixture\%sTransactionKernel', $copy, $copy === 'First' ? 'Acme' : 'Other');
                $kernel::init();
                $kernel::container();
            }

            header('X-Plugin-Started: yes');
            header('X-State: ' . (isset($wpdb->middaglib_transaction_state) ? 'there' : 'none'));
        }

        if (isset($_GET['format'])) {
            $wpdb->middaglib_transaction_state = $_GET['format'] === 'older' ? (object) ['version' => 1, 'depth' => 0, 'ended' => false] : 'x';
            AcmeTransactionKernel::init();
            // The page fails when the plugin did not start.
            AcmeTransactionKernel::container();
            header('X-Plugin-Started: yes');
        }
    }, 'accepted_args' => 0]]],
    'pre_uninstall_plugin' => [10 => [['function' => static function () use ($saving): void {
        global $wpdb;

        if ($saving === 'direct') {
            $wpdb->query('START TRANSACTION');
        } elseif ($saving !== null) {
            $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'orders_'));
            $GLOBALS['saving'] = new Fiber(static fn (): mixed => $adapter->transaction(static fn (): mixed => Fiber::suspend()));
            $GLOBALS['saving']->start();
        }
    }, 'accepted_args' => 0]]],
];

if ($path === '/nonce') {
    define('WP_USE_THEMES', false);

    require $wordpressDir . '/wp-load.php';
    echo wp_create_nonce((string) $_GET['of']);

    return;
}

$path = $path === '/' ? '/index.php' : $path;
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $path;
$_SERVER['SCRIPT_FILENAME'] = $wordpressDir . $path;
chdir(\dirname($wordpressDir . $path));

require $wordpressDir . $path;
