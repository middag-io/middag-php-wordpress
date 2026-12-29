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
    'the route does not receive the fields of the form' => [
        ['src/Http/WpRequestFactory.php', "            \$request->get_body_params(),\n            \$attributes,", "            [],\n            \$attributes,"],
    ],
];
