<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\WordPress\Tests\Cases\Host\Names;

// The address of a name: WordPress asks PHP for it, and a case has names of its
// own. PHP takes a function of ours only in the place of one that is off:
// php -d disable_functions=gethostbyname vendor/bin/phpunit
if (!function_exists('gethostbyname')) {
    function gethostbyname(string $hostname): string
    {
        return (Names::$of instanceof Closure ? (Names::$of)($hostname) : gethostbynamel($hostname))[0] ?? $hostname;
    }
}
