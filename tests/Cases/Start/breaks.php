<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

return [
    'what another version prepared is used' => [
        'by' => ['a18'],
        ['src/Runtime/WpContainerCache.php', 'json_encode([$componentName, $pluginVersion, $environment,', 'json_encode([$componentName, $environment,'],
    ],
];
