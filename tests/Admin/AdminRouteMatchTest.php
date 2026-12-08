<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Admin;

use Middag\Framework\Http\HttpKernelFactory;
use Middag\WordPress\Admin\AdminPageFallbackInterface;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Http\Routing\WpRouter;
use Middag\WordPress\Tests\Runtime\Fixture\Admin\PageFallback;
use Middag\WordPress\Tests\Runtime\Fixture\Admin\ThingsController;
use Middag\WordPress\Tests\Runtime\Fixture\AdminKernel;
use Middag\WordPress\Tests\Runtime\Fixture\CallbackPass;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Routing\Matcher\UrlMatcherInterface;
use Symfony\Component\Routing\Route;

/**
 * WP-007 rule 7 and WP-008 rule 23: the admin entry matches once, with the
 * kernel's own URL matcher on the request the kernel handles, and hands the
 * kernel the approved route, so the route the gate decided is the route the
 * kernel runs. A route of another page answers the same 404 as a missing
 * route whatever the matcher answers: a match behind a condition, a
 * trailing-slash redirect, a 405 or a CORS preflight.
 *
 * @internal
 */
#[CoversClass(AdminRouteRegistrar::class)]
final class AdminRouteMatchTest extends AdminEntryTestCase
{
    private const string THINGS = 'admin-fixture-things';

    private const string REPORTS = 'admin-fixture-reports';

    private const array PROBE = ['HTTP_X_PROBE' => '1'];

    #[Test]
    public function aConditionedRouteOfAnotherPageAnswers404(): void
    {
        // `/things/{a}/cond` belongs to the things page and matches only with
        // the header: the reports key never reaches it under the reports base.
        $this->grant('things.report');

        $foreign = $this->answer(self::REPORTS, '/things/report/cond', 'GET', self::PROBE);

        self::assertSame(404, $foreign['status']);
        self::assertSame([], $foreign['ran']);
        self::assertSame($this->answer(self::REPORTS, '/nowhere', 'GET', self::PROBE), $foreign);

        // Without the header nothing matches there: the reports fallback.
        $plain = $this->answer(self::REPORTS, '/things/report/cond');
        self::assertSame([[self::REPORTS, '/things/report/cond']], $plain['fallback']);
        self::assertSame([], $plain['ran']);
    }

    #[Test]
    public function aConditionedRouteOfAnotherPageListedFirstAnswers404(): void
    {
        // `/things/{a}/{b}/probe` (things, behind the header) is listed before
        // `/things/report/{b}/probe` (reports, open): with the header the
        // kernel would run the things route, so the entry answers 404.
        $this->grant('things.report');

        $foreign = $this->answer(self::REPORTS, '/things/report/1/probe', 'GET', self::PROBE);

        self::assertSame(404, $foreign['status']);
        self::assertSame([], $foreign['ran']);
        self::assertSame($this->answer(self::REPORTS, '/nowhere', 'GET', self::PROBE), $foreign);

        // Without the header the reports route is the match, and it runs.
        $own = $this->answer(self::REPORTS, '/things/report/1/probe');
        self::assertSame(200, $own['status']);
        self::assertSame(['report_probe'], $own['ran']);
    }

    #[Test]
    public function theKernelRunsTheRouteTheGateChecked(): void
    {
        $this->trapLateMatches();
        $this->grant('things.view', 'things.report');

        // The registrar and the kernel read the same request: the header
        // selects the conditioned route in both.
        self::assertSame(['cond'], $this->answer(self::THINGS, '/things/x/cond', 'GET', self::PROBE)['ran']);
        self::assertSame(['probe'], $this->answer(self::THINGS, '/things/x/1/probe', 'GET', self::PROBE)['ran']);
        self::assertSame(['report_probe'], $this->answer(self::REPORTS, '/things/report/1/probe')['ran']);
        self::assertSame(['index'], $this->answer(self::THINGS, '/things')['ran']);
        self::assertSame(['report'], $this->answer(self::REPORTS, '/things/report')['ran']);

        $store = $this->answer(self::THINGS, '/things', 'POST');
        self::assertSame(303, $store['status']);
        self::assertSame(['store'], $store['ran']);

        // The kernel's RouterListener never matched again.
        self::assertSame(0, LateMatchTrap::$calls);
    }

    #[Test]
    public function aTablesNamespacedQueryLeavesThePageSlugToWordPress(): void
    {
        // A table names its query under its own key, so `page` stays the menu
        // slug the registrar finds the plugin's page by.
        $this->grant('things.view');
        $this->reboot();
        $this->request('admin.php', ['page' => self::THINGS, 'route' => '/things', 'things' => ['page' => '2', 'sort' => 'title']]);

        $this->adminInit();
        $this->renderPage();

        self::assertSame(['index'], ThingsController::$ran, 'the page was found and its route ran');
        self::assertSame([], PageFallback::$calls);
    }

    #[Test]
    public function aRouteWithoutAControllerIsNeverHandedToTheKernel(): void
    {
        $this->trapLateMatches();
        $this->grant('things.view');
        $bare = static function (): void {
            $router = AdminKernel::get(WpRouter::class);
            self::assertInstanceOf(WpRouter::class, $router);
            $router->getRoutes()->add('things_bare', new Route('/things/bare'));
        };

        $answer = $this->answer(self::THINGS, '/things/bare', 'GET', [], $bare);

        self::assertSame(404, $answer['status']);
        self::assertSame($this->answer(self::THINGS, '/nowhere'), $answer);
        self::assertSame(0, LateMatchTrap::$calls);
    }

    #[Test]
    public function aMethodNotAllowedOfAnotherPagesRouteAnswers404(): void
    {
        // things_detail takes GET only; under the reports base its 405 would
        // tell that it exists.
        $this->grant('things.report');

        $foreign = $this->answer(self::REPORTS, '/things/report/1/detail', 'POST');

        self::assertSame(404, $foreign['status']);
        self::assertSame($this->answer(self::REPORTS, '/things/report/nowhere', 'POST'), $foreign);
        self::assertSame($this->answer(self::REPORTS, '/nowhere', 'POST'), $foreign);

        // A route of the page itself keeps its 405, after the gate.
        self::assertSame(403, $this->answer(self::THINGS, '/things/open', 'POST')['status']);

        $this->grant('things.view');
        $own = $this->answer(self::THINGS, '/things/open', 'POST');

        self::assertSame(405, $own['status']);
        self::assertSame(['GET'], $own['headers']['Allow'] ?? null);
        self::assertSame([], $own['ran']);
    }

    #[Test]
    public function aRedirectToAnotherPagesRouteAnswers404(): void
    {
        AdminKernel::$change = static function (ContainerBuilder $builder): void {
            self::useRecordingEmitter($builder);
            $builder->removeAlias(AdminPageFallbackInterface::class);
        };
        $this->grant('things.report');

        // From the https admin the matcher redirects to the http-only
        // things_plain.
        $foreign = $this->answer(self::REPORTS, '/things/report/plain');

        self::assertSame(404, $foreign['status']);
        self::assertArrayNotHasKey('Location', $foreign['headers']);
        self::assertSame($this->answer(self::REPORTS, '/nowhere'), $foreign);

        // A trailing slash, spelled through a query mark in the route value,
        // would redirect to things_detail: the path it spells is not the path
        // the request reads, so it is the same 404.
        self::assertSame($this->answer(self::REPORTS, '/nowhere'), $this->answer(self::REPORTS, 'things/report/1/detail/?'));
    }

    #[Test]
    public function aRedirectOfThePagesOwnRouteAnswersTheSame404(): void
    {
        AdminKernel::$change = static function (ContainerBuilder $builder): void {
            self::useRecordingEmitter($builder);
            $builder->removeAlias(AdminPageFallbackInterface::class);
        };
        $this->grant('things.view');
        $missing = $this->answer(self::THINGS, '/nowhere');

        // A scheme redirect would downgrade the https admin to http, and on
        // the front end: the entry never answers it.
        $scheme = $this->answer(self::THINGS, '/things/x/plain');

        self::assertSame(404, $scheme['status']);
        self::assertArrayNotHasKey('Location', $scheme['headers']);
        self::assertSame([], $scheme['ran']);
        self::assertSame($missing, $scheme);

        // A route declared with a trailing slash: the route value is trimmed,
        // so its redirect could never be followed through the entry.
        $folder = static function (): void {
            $router = AdminKernel::get(WpRouter::class);
            self::assertInstanceOf(WpRouter::class, $router);
            $router->getRoutes()->add('things_folder', new Route('/things/folder/', ['_controller' => 'unused']));
        };
        $slash = $this->answer(self::THINGS, 'things/folder', 'GET', [], $folder);

        self::assertSame(404, $slash['status']);
        self::assertArrayNotHasKey('Location', $slash['headers']);
        self::assertSame($missing, $slash);
    }

    #[Test]
    public function theSharedContextIsSyncedFromTheRequestAfterTheAllowedMethodsAreProbed(): void
    {
        // The 405 probes each allowed method on the kernel's shared request
        // context; the context then reads the request's own method again.
        AdminKernel::$change = static function (ContainerBuilder $builder): void {
            self::useRecordingEmitter($builder);
            $builder->addCompilerPass(new CallbackPass(static function (ContainerBuilder $container): void {
                $container->getDefinition(HttpKernelFactory::URL_MATCHER_ID)->setPublic(true);
            }));
        };
        $this->grant('things.view');

        self::assertSame(405, $this->answer(self::THINGS, '/things/open', 'POST')['status']);

        $matcher = AdminKernel::get(HttpKernelFactory::URL_MATCHER_ID);
        self::assertInstanceOf(UrlMatcherInterface::class, $matcher);
        self::assertSame('POST', $matcher->getContext()->getMethod());
    }

    #[Test]
    public function aPreflightAnswersTheSame404(): void
    {
        $this->grant('things.view', 'things.report');
        $preflight = ['HTTP_ORIGIN' => 'https://app.example', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET'];

        // The admin entry is same-origin: no preflight is served, for a route
        // of another page or of the page itself.
        $foreign = $this->answer(self::THINGS, '/things/report/open', 'OPTIONS', $preflight);
        $own = $this->answer(self::THINGS, '/things', 'OPTIONS', $preflight);
        $missing = $this->answer(self::THINGS, '/nowhere', 'OPTIONS', $preflight);

        self::assertSame(404, $foreign['status']);
        self::assertArrayNotHasKey('Access-Control-Allow-Origin', $foreign['headers']);
        self::assertSame($missing, $foreign);
        self::assertSame($missing, $own);
    }

    #[Test]
    public function aMatcherFailureOfAnotherPagesRouteAnswersTheSame404(): void
    {
        // `/things/{a}/{b}/explode` belongs to the things page and its
        // condition cannot be evaluated: under the reports base its 500 would
        // tell that it exists.
        $this->grant('things.report');
        $explode = static function (): void {
            $router = AdminKernel::get(WpRouter::class);
            self::assertInstanceOf(WpRouter::class, $router);
            $router->getRoutes()->add('things_explode', new Route('/things/{a}/{b}/explode', ['_controller' => 'unused'], condition: 'undefined_function()'));
        };

        $foreign = $this->answer(self::REPORTS, '/things/report/1/explode', 'GET', [], $explode);

        self::assertSame(404, $foreign['status']);
        self::assertSame([], $foreign['ran']);
        self::assertSame($this->answer(self::REPORTS, '/nowhere', 'GET', [], $explode), $foreign);

        // The same failing route under its own page stays the kernel's 500.
        $this->grant('things.view');
        self::assertSame(500, $this->answer(self::THINGS, '/things/x/1/explode', 'GET', [], $explode)['status']);
    }

    #[Test]
    public function aMatcherFailureOfAnotherPagesRouteListedBeforeAnOwnMatchAnswersThe404(): void
    {
        // `/things/{a}/{b}/boom` (things, a condition that cannot be
        // evaluated) is listed before `/things/report/{b}/boom` (reports):
        // the full matcher fails on the things route, the reports page's own
        // routes match, so the failure is another page's and answers 404.
        $this->grant('things.view', 'things.report');
        $boom = static function (): void {
            $router = AdminKernel::get(WpRouter::class);
            self::assertInstanceOf(WpRouter::class, $router);
            $router->getRoutes()->add('things_boom', new Route('/things/{a}/{b}/boom', ['_controller' => 'unused'], condition: 'undefined_function()'));
            $router->getRoutes()->add('report_boom', new Route('/things/report/{b}/boom', ['_controller' => 'unused']));
        };

        $foreign = $this->answer(self::REPORTS, '/things/report/1/boom', 'GET', [], $boom);

        self::assertSame(404, $foreign['status']);
        self::assertSame([], $foreign['ran']);
        self::assertSame($this->answer(self::REPORTS, '/nowhere', 'GET', [], $boom), $foreign);
    }

    #[Test]
    public function aMatcherFailureIsTheKernels500(): void
    {
        // A condition that cannot be evaluated fails the matcher; the entry
        // answers what the kernel answers for the same path, and never throws.
        $this->grant('things.view');

        $answer = $this->answer(self::THINGS, '/things/broken');
        $kernel = $this->kernelAnswer('/things/broken');

        self::assertTrue($answer['ended']);
        self::assertSame(500, $answer['status']);
        self::assertSame([], $answer['ran']);
        self::assertSame(500, $kernel->getStatusCode());
        self::assertSame($kernel->getContent(), $answer['body']);
        self::assertSame($kernel->headers->all('vary'), $answer['headers']['Vary'] ?? null);
    }

    /**
     * Give the kernel's RouterListener a matcher that records any call.
     */
    private function trapLateMatches(): void
    {
        LateMatchTrap::$calls = 0;
        AdminKernel::$change = static function (ContainerBuilder $builder): void {
            self::useRecordingEmitter($builder);
            $builder->addCompilerPass(new CallbackPass(static function (ContainerBuilder $container): void {
                $container->getDefinition('router_listener')->replaceArgument(0, new Definition(LateMatchTrap::class));
                // The admin entry is then the matcher's one user: kept as a
                // service, so the compile does not inline it.
                $container->getDefinition(HttpKernelFactory::URL_MATCHER_ID)->setPublic(true);
            }));
        };
    }
}
