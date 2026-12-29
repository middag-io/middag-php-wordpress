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

use Middag\WordPress\Tests\Cases\Host\HostedApplication;

return static function (string $folder): void {
    new HostedApplication($folder, ['environment' => 'prod', 'debug' => false]);
};
