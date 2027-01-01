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
    'the headers of WordPress for another site stay' => [
        'by' => ['i05'],
        ['src/Http/WpRestKernel.php', '$this->sapi->remove($name);', ''],
    ],
];
