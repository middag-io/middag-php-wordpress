<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The Composer set of the dump fixture product: what the library fingerprint reads.
return [
    'root' => ['name' => 'acme/dumped', 'version' => '1.0.0', 'reference' => null],
    'versions' => [
        'acme/dumped' => ['version' => '1.0.0', 'reference' => null],
        'middag-io/framework' => ['version' => '2.0.0.0-RC10', 'reference' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'],
        'middag-io/wordpress' => ['version' => '2.0.0.0-RC1', 'reference' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'],
        'symfony/dependency-injection' => ['version' => '7.4.0.0', 'reference' => 'cccccccccccccccccccccccccccccccccccccccc'],
    ],
];
