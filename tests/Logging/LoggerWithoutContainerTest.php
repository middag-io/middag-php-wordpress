<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Logging;

use Middag\WordPress\Logging\LoggerWithoutContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 */
#[CoversClass(LoggerWithoutContainer::class)]
final class LoggerWithoutContainerTest extends TestCase
{
    /**
     * @param array<string, mixed> $context
     */
    #[Test]
    #[TestWith(['the boot stopped: {message}', ['message' => 'no answer, password=hunter2']])]
    #[TestWith(['the boot stopped', ['password' => 'hunter2']])]
    #[TestWith(['the boot stopped', ['wordpress_0123456789abcdef0123456789abcdef' => 'hunter2']])]
    #[TestWith(['the boot stopped: {exception}', ['exception' => new RuntimeException('no answer, password=hunter2')]])]
    public function aSecretDoesNotReachTheLog(string $message, array $context): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'log');
        $previous = ini_set('error_log', $file);

        try {
            LoggerWithoutContainer::create()->critical($message, $context);
        } finally {
            ini_set('error_log', (string) $previous);
        }

        $logged = (string) file_get_contents($file);
        unlink($file);

        self::assertStringContainsString('the boot stopped', $logged);
        self::assertStringNotContainsString('hunter2', $logged);
    }
}
