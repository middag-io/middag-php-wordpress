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
    'a run does not wait for the one before' => [
        ['src/Bus/WpRecurringTurn.php', 'if ($taken === false) {', 'if (false) {'],
    ],
];
