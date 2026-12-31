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
        ['src/Database/WpdbConnectionAdapter.php', '$state->works[] = $work;', '$work(true);'],
    ],
    'what failed is committed' => [
        ['src/Database/WpdbConnectionAdapter.php', '$this->undo($state, $depth, $savepoint, $throwable);', "\$this->control(\$depth === 0 ? 'COMMIT' : 'ROLLBACK TO SAVEPOINT ' . \$savepoint);"],
    ],
];
