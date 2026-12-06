<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The router of `php -S` for the suite's tests over real HTTP: it serves the
// WordPress of WORDPRESS_DIR with RestFixtureKernel booted on
// `plugins_loaded`, so a response goes through `serve_request()` and the
// headers PHP really sends.

use Middag\WordPress\Tests\Integration\Http\Fixture\RestFixtureKernel;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$wordpressDir = rtrim((string) getenv('WORDPRESS_DIR'), '/');

$GLOBALS['wp_filter'] = [
    'plugins_loaded' => [10 => [['function' => static function (): void {
        RestFixtureKernel::init();
    }, 'accepted_args' => 0]]],
];

chdir($wordpressDir);

require $wordpressDir . '/index.php';
