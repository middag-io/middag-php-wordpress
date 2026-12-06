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

use LogicException;
use Middag\Framework\Shared\Util\Environment;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeKernel;
use Middag\WordPress\Tests\Runtime\Fixture\BootRecorder;
use Middag\WordPress\Tests\Runtime\Fixture\OrdersKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(WpKernel::class)]
final class KernelTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_actions'] = [];
        AcmeKernel::$wireCount = 0;
        WpKernel::resetAll();
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        unset($GLOBALS['__wp_test_actions'], $GLOBALS['__wp_test_current_action'], $GLOBALS['__wp_test_query_vars']);
    }

    #[Test]
    public function initIsIdempotent(): void
    {
        AcmeKernel::init();
        $container = AcmeKernel::container();

        AcmeKernel::init();

        self::assertSame($container, AcmeKernel::container());
        self::assertSame(1, AcmeKernel::$wireCount);
        self::assertCount(1, $GLOBALS['__wp_test_actions']['init']);
    }

    #[Test]
    public function theBootStepsRunInOrder(): void
    {
        BootRecorder::reset();

        OrdersKernel::init();

        // Build (step 4), hook classes (step 6), entries (step 8).
        self::assertSame(['build', 'hooks', 'wire'], BootRecorder::$events);
        BootRecorder::reset();
    }

    #[Test]
    public function theHintIsReportedBeforeTheBuildOnBothPaths(): void
    {
        BootRecorder::reset();
        Environment::reset();
        $GLOBALS['__wp_test_environment_type'] = 'staging';

        try {
            OrdersKernel::init();

            self::assertSame('staging', BootRecorder::$atBuild['hint']);
        } finally {
            unset($GLOBALS['__wp_test_environment_type']);
            Environment::reset();
            BootRecorder::reset();
        }
    }

    #[Test]
    public function getBeforeBootThrowsKernelBootException(): void
    {
        $this->expectException(KernelBootException::class);
        $this->expectExceptionMessage(AcmeKernel::class . '::init()');

        AcmeKernel::get(AcmeKernel::MARKER);
    }

    #[Test]
    public function theDocumentedFrontWiringRunsAMatchedRouteOnce(): void
    {
        AcmeKernel::init();

        $public = AcmeKernel::get(PublicRouteRegistrar::class);
        self::assertInstanceOf(PublicRouteRegistrar::class, $public);

        $runs = 0;
        $public->addRoute('orders', '^orders/?$', static function () use (&$runs): void {
            ++$runs;
        });

        // The entry hooks of the documented wire(): register() on init, handle() on template_redirect.
        add_action('init', static fn () => AcmeKernel::get(PublicRouteRegistrar::class)->register(), 5);
        add_action('template_redirect', static fn () => AcmeKernel::handle());

        $GLOBALS['__wp_test_current_action'] = 'init';
        do_action('init');

        self::assertCount(1, $GLOBALS['__wp_test_actions']['template_redirect'], 'register() adds no template_redirect hook.');

        $GLOBALS['__wp_test_query_vars'] = [$public->queryVar() => 'orders'];
        $GLOBALS['__wp_test_current_action'] = 'template_redirect';
        do_action('template_redirect');

        self::assertSame(1, $runs, 'The matched front route runs once.');
    }

    #[Test]
    public function handleFollowsTheCurrentAction(): void
    {
        AcmeKernel::init();

        $public = AcmeKernel::get(PublicRouteRegistrar::class);
        self::assertInstanceOf(PublicRouteRegistrar::class, $public);

        $runs = 0;
        $public->addRoute('orders', '^orders/?$', static function () use (&$runs): void {
            ++$runs;
        });
        $GLOBALS['__wp_test_query_vars'] = [$public->queryVar() => 'orders'];

        // The front entry dispatches the matched route on template_redirect.
        $GLOBALS['__wp_test_current_action'] = 'template_redirect';
        AcmeKernel::handle();
        self::assertSame(1, $runs);

        // The admin early entry is not wired yet: an explicit error, never an unknown service.
        $GLOBALS['__wp_test_current_action'] = 'admin_init';

        try {
            AcmeKernel::handle();
            self::fail('handle() on admin_init must throw.');
        } catch (LogicException $logicException) {
            self::assertSame(
                AcmeKernel::class . '::handle() on "admin_init": admin entry wiring lands in a later release.',
                $logicException->getMessage(),
            );
        }

        // Any other action, or none, reaches no registrar.
        foreach (['init', false] as $action) {
            $GLOBALS['__wp_test_current_action'] = $action;

            try {
                AcmeKernel::handle();
                self::fail('handle() outside its two actions must throw.');
            } catch (LogicException $exception) {
                self::assertStringContainsString('::handle() runs on "admin_init" or "template_redirect"', $exception->getMessage());
            }
        }

        self::assertSame(1, $runs, 'Only the template_redirect call dispatched the route.');
    }
}
