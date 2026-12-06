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
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\Framework\Shared\Util\Environment;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Fixture\Acme\Greeter;
use Middag\WordPress\Tests\Fixture\Acme\GreeterFacade;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeKernel;
use Middag\WordPress\Tests\Runtime\Fixture\BootRecorder;
use Middag\WordPress\Tests\Runtime\Fixture\MissingDependencyFactory;
use Middag\WordPress\Tests\Runtime\Fixture\OrdersKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;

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
    public function anAccessorResolves(): void
    {
        AcmeKernel::init();

        $greeter = AcmeKernel::get(Greeter::class);

        self::assertInstanceOf(Greeter::class, $greeter);
        self::assertSame($greeter, GreeterFacade::getFacadeRoot());
    }

    #[Test]
    public function aHostEntryResolves(): void
    {
        AcmeKernel::init();

        $marker = AcmeKernel::get(AcmeKernel::MARKER);

        self::assertInstanceOf(stdClass::class, $marker);
        self::assertSame('acme', $marker->product);
    }

    #[Test]
    public function aPrivateServiceThrowsNotFoundAndCitesTheTag(): void
    {
        AcmeKernel::init();

        // A service of the container, neither an accessor nor a host entry,
        // and an id the container never had.
        foreach ([WpRequestFactory::class, 'fixture.nowhere'] as $id) {
            try {
                AcmeKernel::get($id);
                self::fail('A private id must throw.');
            } catch (ServiceNotFoundException $serviceNotFoundException) {
                self::assertSame($id, $serviceNotFoundException->getId());
                self::assertStringContainsString('"' . $id . '"', $serviceNotFoundException->getMessage());
                self::assertStringContainsString('"' . HostVisibilityPass::HOST_ENTRY_TAG . '"', $serviceNotFoundException->getMessage());
                self::assertStringContainsString(AcmeKernel::class . '::hostEntries()', $serviceNotFoundException->getMessage());
                self::assertStringNotContainsString('public', $serviceNotFoundException->getMessage());
            }
        }
    }

    #[Test]
    public function aNotFoundExceptionForAnotherIdReachesTheCallerAsThrown(): void
    {
        AcmeKernel::init();

        // The host entry is readable; building it fails on a dependency of
        // its own. That exception names the dependency, not the entry, and
        // must not be rewritten into the "list the id in hostEntries()"
        // message about the entry.
        try {
            AcmeKernel::get(AcmeKernel::BROKEN_ENTRY);
            self::fail('The missing dependency must throw.');
        } catch (ServiceNotFoundException $serviceNotFoundException) {
            self::assertSame(MissingDependencyFactory::ABSENT, $serviceNotFoundException->getId());
            self::assertSame('The dependency "' . MissingDependencyFactory::ABSENT . '" of the host entry is missing.', $serviceNotFoundException->getMessage());
            self::assertStringNotContainsString('hostEntries()', $serviceNotFoundException->getMessage());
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

        // The admin early entry runs the product's registrar, which acts only
        // on admin.php with a page slug the product registered: here neither.
        $GLOBALS['__wp_test_current_action'] = 'admin_init';
        $GLOBALS['pagenow'] = 'admin-post.php';

        try {
            AcmeKernel::handle();
        } finally {
            unset($GLOBALS['pagenow']);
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
