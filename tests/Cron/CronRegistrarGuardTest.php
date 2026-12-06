<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cron;

use Middag\WordPress\Cron\CronRegistrar;
use Middag\WordPress\Cron\Enum\CronInterval;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Translation\WpTranslator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

/**
 * WP-009, rule 12; WP-010, rule 33: a cron callback outside the kernel logs
 * its exception once, with the object, and never rethrows.
 *
 * @internal
 */
#[CoversClass(CronRegistrar::class)]
final class CronRegistrarGuardTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['__wp_test_filters'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_actions'], $GLOBALS['__wp_test_filters'], $GLOBALS['__wp_test_next_scheduled'], $GLOBALS['__wp_test_recurring_events']);
    }

    #[Test]
    public function exceptionIsLoggedOnceWithTheObject(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<array-key, mixed>}> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };
        $failure = new RuntimeException('sync failed');
        $registrar = new CronRegistrar(new WpComponentContext('acme', '1.0.0'), new WpTranslator(new WpComponentContext('acme', '1.0.0')), $logger);
        $registrar->addEvent('acme_sync', CronInterval::Hourly, static function () use ($failure): never {
            throw $failure;
        });
        $registrar->register();

        // The guard returns: an uncaught exception would end the cron request.
        ($GLOBALS['__wp_test_actions']['acme_sync'][0]['callback'])();

        self::assertCount(1, $logger->records);
        self::assertSame('error', $logger->records[0]['level']);
        self::assertSame($failure, $logger->records[0]['context']['exception']);
        self::assertSame('acme_sync', $logger->records[0]['context']['hook']);
    }
}
