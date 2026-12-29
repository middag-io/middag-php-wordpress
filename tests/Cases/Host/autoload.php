<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// For every process of the cases. An application is the one of the framework, and
// `<Set>/App/src` has the classes that are other ones in a plugin of WordPress.
$loader = require dirname(__DIR__, 3) . '/vendor/autoload.php';

spl_autoload_register(static function (string $class): void {
    if (preg_match('/^Middag\\\Framework\\\Tests\\\Cases\\\(\w+)\\\App\\\src\\\(.+)$/', $class, $match) === 1) {
        $file = dirname(__DIR__) . "/{$match[1]}/App/src/" . str_replace('\\', '/', $match[2]) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
}, prepend: true);

return $loader;
