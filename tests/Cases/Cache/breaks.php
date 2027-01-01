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
    'an entry has no period in a cache server' => [
        ['src/Cache/WpObjectCacheAdapter.php', 'wp_cache_set($id, [$value], $this->group, $lifetime)', 'wp_cache_set($id, [$value], $this->group, 0)'],
    ],
    'an entry has no period in the options table' => [
        ['src/Cache/WpObjectCacheAdapter.php', '$lifetime > 0 ? $lifetime : $this->noExpiryTransientLifetime', '$this->noExpiryTransientLifetime'],
    ],
];
