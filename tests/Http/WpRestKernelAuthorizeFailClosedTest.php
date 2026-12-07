<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http;

use Middag\WordPress\Http\WpRestKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Throwable;
use WP_Error;

/**
 * WP-009 rule 12: a REST permission check that throws is logged once with the
 * exception object and denied; a logger that throws does not change the
 * outcome.
 *
 * @internal
 */
#[CoversClass(WpRestKernel::class)]
final class WpRestKernelAuthorizeFailClosedTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_filters'] = [];
        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_filters'], $GLOBALS['__wp_test_actions'], $GLOBALS['__wp_test_did_action'], $GLOBALS['__wp_test_options']);
    }

    #[Test]
    public function authorizeDeniesAndLogsWhenResolvingTheRequirementThrows(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, mixed}> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [(string) $level, $context['exception'] ?? null];
            }
        };

        // A controller class that cannot be read: resolving its access requirement throws.
        $outcome = RestKernelHarness::kernel(logger: $logger)->authorize('Acme\Missing\Controller', 'show', new ConfigurableRestRequest());

        self::assertInstanceOf(WP_Error::class, $outcome);
        self::assertSame(403, $outcome->get_error_data()['status'] ?? null, 'fail closed');
        self::assertCount(1, $logger->records, 'logged once');
        self::assertSame('critical', $logger->records[0][0]);
        self::assertInstanceOf(Throwable::class, $logger->records[0][1], 'with the exception object');
    }

    #[Test]
    public function authorizeStillDeniesWhenTheLoggerThrows(): void
    {
        $logger = new class extends AbstractLogger {
            public function log($level, string|Stringable $message, array $context = []): void
            {
                throw new RuntimeException('The sink is down.');
            }
        };

        $outcome = RestKernelHarness::kernel(logger: $logger)->authorize('Acme\Missing\Controller', 'show', new ConfigurableRestRequest());

        self::assertInstanceOf(WP_Error::class, $outcome);
        self::assertSame(403, $outcome->get_error_data()['status'] ?? null);
    }
}
