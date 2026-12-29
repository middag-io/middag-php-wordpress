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
    'the page has the version of nobody' => [
        'by' => ['k08'],
        ['src/Http/Inertia/WpInertiaConfiguration.php', 'version: $component->assetVersion(),', "version: 'one',"],
    ],
];
