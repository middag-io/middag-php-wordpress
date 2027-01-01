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
    'an address inside is not refused' => [
        ['src/Http/Client/WpDestinationGuard.php', 'if (!$this->allowedPrivate($host, $url)) {', 'if (false) {'],
    ],
];
