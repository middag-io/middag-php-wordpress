<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The plugin of a case in a request of the site. See ../Host/web.php.

use Composer\Autoload\ClassLoader;
use Middag\WordPress\Tests\Cases\Host\CaseKernel;
use Middag\WordPress\Tests\Cases\Host\HostedApplication;
use Middag\WordPress\Tests\Cases\Host\OtherKernel;
use Middag\WordPress\Tests\Cases\Host\Plugin;

return static function (string $folder): void {
    $other = (string) getenv('CASE_OTHER');

    foreach (array_filter([$folder, $other]) as $plugin) {
        $composer = json_decode((string) file_get_contents("{$plugin}/composer.json"), true, 512, JSON_THROW_ON_ERROR);
        array_values(ClassLoader::getRegisteredLoaders())[0]->addPsr4((string) array_key_first($composer['autoload']['psr-4']), "{$plugin}/src");
    }

    $step = json_decode((string) getenv('CASE_STEP'), true, 512, JSON_THROW_ON_ERROR);
    $error = null;
    $log = "{$folder}/start.log";
    @unlink($log);
    $before = ini_set('error_log', $log);

    try {
        new HostedApplication(
            $folder,
            array_intersect_key($step, ['environment' => 1, 'version' => 1]),
            // A setting that is wrong: a number that the library does not take.
            new Plugin('', options: ($step['settings_ok'] ?? true) ? [] : ['maxRedeliveries' => 0]),
        );
        if ($other !== '') {
            new HostedApplication($other, ['environment' => 'production'], new Plugin('', name: 'other'), OtherKernel::class);
        }
    } catch (Throwable $throwable) {
        $error = $throwable->getMessage();
    }

    // What a plugin calls more than once in a request.
    for ($call = 0; $call < 2; ++$call) {
        try {
            CaseKernel::init();
            CaseKernel::container();
        } catch (Throwable) {
        }
    }

    ini_set('error_log', (string) $before);
    $lines = (string) @file_get_contents($log);
    file_put_contents('php://stderr', $lines);
    // Each start that does not happen leaves one line.
    file_put_contents("{$folder}/start.json", json_encode(['error' => $error, 'tries' => $error === null ? 1 : substr_count($lines, ' failed to boot and is inactive: ')], JSON_THROW_ON_ERROR));
};
