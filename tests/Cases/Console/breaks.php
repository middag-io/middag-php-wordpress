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
    'a person at a terminal is not heard' => [
        'by' => ['c06'],
        ['src/Bus/MessengerConsole.php', '            $code = $application->run($input, $output);', '            $input->setInteractive(false);
            $code = $application->run($input, $output);'],
    ],
    'with no terminal nothing is refused' => [
        ['src/Bus/MessengerConsole.php', 'if ($asks && (', 'if (false && ('],
    ],
    'a wrong call ends as any failure' => [
        ['src/Bus/MessengerConsole.php', 'return $this->fail($errors, self::USAGE, $exception->getMessage());', 'return $this->fail($errors, 1, $exception->getMessage());'],
    ],
];
