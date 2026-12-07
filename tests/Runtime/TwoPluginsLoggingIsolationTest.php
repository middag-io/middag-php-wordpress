<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Middag\Framework\Logging\Contract\ActorResolverInterface;
use Middag\Framework\Logging\Contract\OriginResolverInterface;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeKernel;
use Middag\WordPress\Tests\Runtime\Fixture\OtherKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * WP-009 rule 10: two plugins in one request hold their own actor and origin
 * resolvers, logger and renderer, each built over its own component; neither
 * reads the other's or a library static. A task of one plugin is `system`
 * and `task` in its own lines only.
 *
 * @internal
 */
#[CoversClass(WpBootstrap::class)]
final class TwoPluginsLoggingIsolationTest extends TestCase
{
    private false|string $originalLog = false;

    private string $log = '';

    protected function setUp(): void
    {
        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['__wp_test_filters'] = [];
        WpKernel::resetAll();
        $log = tempnam(sys_get_temp_dir(), 'wpl');
        self::assertIsString($log);
        $this->log = $log;
        $this->originalLog = ini_set('error_log', $log);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->originalLog);
        @unlink($this->log);
        WpKernel::resetAll();
        unset($GLOBALS['__wp_test_actions'], $GLOBALS['__wp_test_filters'], $GLOBALS['__wp_test_current_action'], $GLOBALS['__wp_test_user_id']);
    }

    #[Test]
    public function eachContainerHasItsOwnLoggingParts(): void
    {
        AcmeKernel::init();
        OtherKernel::init();

        foreach ([LoggerInterface::class, ActorResolverInterface::class, OriginResolverInterface::class, ExceptionRendererInterface::class] as $id) {
            self::assertNotSame(AcmeKernel::get($id), OtherKernel::get($id), $id . ' is one per container');
        }

        // A messenger task of acme runs while user 7 is logged in.
        $GLOBALS['__wp_test_user_id'] = 7;
        $GLOBALS['__wp_test_current_action'] = 'acme_messenger_run';
        $acme = AcmeKernel::get(LoggerInterface::class);
        $other = OtherKernel::get(LoggerInterface::class);
        self::assertInstanceOf(LoggerInterface::class, $acme);
        self::assertInstanceOf(LoggerInterface::class, $other);
        $acme->warning('from acme');
        $other->warning('from other');

        $lines = (string) file_get_contents($this->log);
        self::assertMatchesRegularExpression('/\[acme\] WARNING from acme \| actor=system origin=task/', $lines, "acme's task is its own");
        self::assertMatchesRegularExpression('/\[other\] WARNING from other \| actor=user:7 origin=web/', $lines, "other never reads acme's task");
    }
}
