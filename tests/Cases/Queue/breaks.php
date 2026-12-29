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
    'nobody is told of a delivery that was lost' => [
        'by' => ['q46', 'q49'],
        ['src/Bus/WpFailureRoute.php', '$this->logger->warning(\'A delivery of {message_class} on transport {transport} was lost and runs again', '(static fn (string $message, array $context): null => null)(\'A delivery of {message_class} on transport {transport} was lost and runs again'],
    ],
    'a lost job has no end' => [
        ['src/Bus/WpFailureRoute.php', 'if (!$strategy->isRetryable($envelope, $lost)) {', 'if (false) {'],
    ],
];
