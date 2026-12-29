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
    'what waits for the commit runs at once' => [
        ['src/Database/WpdbConnectionAdapter.php', '$pending->works[] = $work;', '$work(true);'],
    ],
    'what failed is committed' => [
        ['src/Database/WpdbConnectionAdapter.php', "\$this->control(\$depth === 0 ? 'ROLLBACK' :", "\$this->control(\$depth === 0 ? 'COMMIT' :"],
    ],
];
