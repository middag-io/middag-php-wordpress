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
    'a new version leaves no mark that the log of production has' => [
        'by' => ['t05'],
        ['src/Runtime/WpKernel.php', "->warning('version_started')", "->info('version_started')"],
    ],
    'a warning is not written' => [
        ['src/Logging/WpErrorLogLogger.php', 'self::SEVERITY[LogLevel::DEBUG] : self::SEVERITY[LogLevel::WARNING]', 'self::SEVERITY[LogLevel::DEBUG] : self::SEVERITY[LogLevel::EMERGENCY]'],
    ],
];
