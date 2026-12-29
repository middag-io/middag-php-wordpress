<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

return [
    'a module that failed stops the others' => [
        ['src/Runtime/WpModules.php', '$this->policy->handle($module, $e);', 'throw $e;'],
    ],
];
