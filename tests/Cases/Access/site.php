<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The plugin of the set in a request of the site. See ../Host/web.php.

use Middag\Framework\Tests\Cases\Access\App\src\Permissions;
use Middag\WordPress\Tests\Cases\Host\CaseKernel;
use Middag\WordPress\Tests\Cases\Host\HostedApplication;
use Middag\WordPress\Tests\Cases\Host\Pages;
use Middag\WordPress\Tests\Cases\Host\Plugin;

return static function (string $folder): void {
    // Our screen: a page of the site that gives its numbers to who signed in.
    add_action('template_redirect', static function (): void {
        if (parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/our-screen') {
            header('X-Rest: ' . wp_create_nonce('wp_rest'));
            header('X-Page: ' . wp_create_nonce('proof:proof'));
            header('X-Leave: ' . wp_create_nonce('log-out'));

            exit;
        }
    }, 0);
    add_filter('user_has_cap', Permissions::of(...), 10, 4);

    new HostedApplication($folder, ['environment' => 'prod', 'debug' => false], new Plugin(
        '',
        wire: static function (CaseKernel $kernel) use ($folder): void {
            $names = array_map(static fn (string $file): string => 'Middag\Framework\Tests\Cases\Access\App\src\\' . basename($file, '.php'), glob("{$folder}/src/*.php") ?: []);
            Pages::register($kernel, array_values(array_filter($names, static fn (string $name): bool => str_contains((string) file_get_contents("{$folder}/src/" . substr((string) strrchr($name, '\\'), 1) . '.php'), '#[Route('))));
        },
        capabilities: Permissions::MAP,
    ));
};
