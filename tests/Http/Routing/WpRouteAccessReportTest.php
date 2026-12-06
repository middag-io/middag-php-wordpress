<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Routing;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Csrf;
use Middag\Framework\Http\Console\RoutesAccessCommand;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\RouteAccessRow;
use Middag\WordPress\Http\Contract\RestControllerInterface;
use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Http\Routing\RestRoute;
use Middag\WordPress\Http\Routing\RestRouteAttributeRegistrar;
use Middag\WordPress\Http\Routing\RestRouteRegistrar;
use Middag\WordPress\Http\Routing\WpRouteAccessReport;
use Middag\WordPress\Http\Routing\WpRouter;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Tests\Http\RestKernelHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Routing\Attribute\Route as RouteAttribute;
use Symfony\Component\Routing\Route;

/**
 * WP-008 rule 27: the report merges the admin and front routes of the router
 * and the REST routes of both registrars into one collection with prefixed
 * names, and the framework's route access command reads it: `--changed`
 * lists the routes whose source is `default` and `--strict` fails for them
 * and prints every route exempt from CSRF.
 *
 * @internal
 */
#[CoversClass(WpRouteAccessReport::class)]
final class WpRouteAccessReportTest extends TestCase
{
    #[Test]
    public function mergesTheThreeSurfaces(): void
    {
        $rows = [];

        foreach ($this->report()->rows() as $row) {
            $rows[$row->name] = [$row->path, $row->methods, $row->access, $row->source, $row->capabilities, $row->csrf];
        }

        $expected = [
            'admin:reports_index' => ['/reports', ['GET'], 'login+capability', 'declared', ['reports.view'], RouteAccessRow::CSRF_CHECKED],
            'admin:reports_open' => ['/reports/open', ['GET'], 'login', 'default', [], RouteAccessRow::CSRF_CHECKED],
            'front:hook' => ['/hooks/{source}', ['POST'], 'public', 'opt-out', [], RouteAccessRow::CSRF_EXEMPT],
            'rest:ANY /acme/v1/status ' . ReportAttributeController::class . '::status' => ['/acme/v1/status', [], 'public', 'opt-out', [], RouteAccessRow::CSRF_CHECKED],
            'rest:GET /acme/v1/items/(?P<id>\d+) ' . ReportListedController::class . '::show' => ['/acme/v1/items/(?P<id>\d+)', ['GET'], 'login+capability', 'declared', ['items.view'], RouteAccessRow::CSRF_CHECKED],
        ];

        // The rows are sorted by name, so two runs can be compared in CI.
        self::assertSame($expected, $rows);
    }

    #[Test]
    public function listsARouteRegisteredDirectlyThroughTheRestKernel(): void
    {
        $kernel = RestKernelHarness::kernel();
        $kernel->registerRoute('acme/v1', '/direct', ['POST'], ReportDirectController::class, 'go');

        $rows = [];

        foreach ($this->report($kernel)->rows() as $row) {
            $rows[$row->name] = [$row->path, $row->methods, $row->access, $row->capabilities];
        }

        self::assertSame(
            ['/acme/v1/direct', ['POST'], 'login+capability', ['items.edit']],
            $rows['rest:POST /acme/v1/direct ' . ReportDirectController::class . '::go'] ?? null,
        );

        // A route both a registrar builds and the kernel registered is one row.
        self::assertCount(6, $rows);
    }

    #[Test]
    public function changedListsDefaultSourceRoutes(): void
    {
        $tester = new CommandTester(new RoutesAccessCommand($this->report()->routes(), new AccessRequirementReader(), true, true));
        $tester->execute(['--changed' => true, '--format' => 'json']);

        $json = json_decode($tester->getDisplay(), true);
        self::assertIsArray($json);
        self::assertSame(['admin:reports_open'], array_column($json['routes'] ?? [], 'name'));
    }

    #[Test]
    public function strictListsEveryExemptRoute(): void
    {
        $tester = new CommandTester(new RoutesAccessCommand($this->report()->routes(), new AccessRequirementReader(), true, true));
        $status = $tester->execute(['--strict' => true, '--format' => 'json']);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('CSRF exempt: front:hook (/hooks/{source})', $tester->getDisplay());
        self::assertStringNotContainsString('CSRF exempt: rest:', $tester->getDisplay());
    }

    #[Test]
    public function listsTheRestRoutesOfTheRegistrarsWithoutRestApiInit(): void
    {
        // WP-CLI fires no rest_api_init: the registrars never registered.
        $kernel = RestKernelHarness::kernel();
        $report = $this->report($kernel, registered: false);

        self::assertSame([], $kernel->registeredRoutes());

        $names = array_map(static fn (RouteAccessRow $row): string => $row->name, $report->rows());
        self::assertContains('rest:ANY /acme/v1/status ' . ReportAttributeController::class . '::status', $names);
        self::assertContains('rest:GET /acme/v1/items/(?P<id>\d+) ' . ReportListedController::class . '::show', $names);
        self::assertCount(5, $names);

        $tester = new CommandTester(new RoutesAccessCommand($report->routes(), new AccessRequirementReader(), true, true));
        $tester->execute(['--format' => 'json']);

        $json = json_decode($tester->getDisplay(), true);
        self::assertIsArray($json);
        self::assertSame($names, array_column($json['routes'] ?? [], 'name'));
    }

    private function report(?WpRestKernel $kernel = null, bool $registered = true): WpRouteAccessReport
    {
        $kernel ??= RestKernelHarness::kernel();
        $router = new WpRouter();
        $router->register('reports_index', '/reports', ReportAdminController::class, 'index', [], ['GET']);
        $router->register('reports_open', '/reports/open', ReportAdminController::class, 'open', [], ['GET']);
        $router->getRoutes()->add('hook', new Route('/hooks/{source}', ['_controller' => [ReportAdminController::class, 'hook']], options: [PublicRouteRegistrar::FRONT_OPTION => true], methods: ['POST']));

        $context = new WpComponentContext('acme', '1.0.0');
        $imperative = new RestRouteRegistrar(new ServiceLocator([ReportListedController::class => static fn (): ReportListedController => new ReportListedController()]), $kernel, $context);
        $imperative->addController(ReportListedController::class);

        $attribute = new RestRouteAttributeRegistrar($kernel, $context, new ServiceLocator([ReportAttributeController::class => static fn (): ReportAttributeController => new ReportAttributeController()]));
        $attribute->addController(ReportAttributeController::class);

        // Register them as rest_api_init does, through the one kernel.
        if ($registered) {
            $imperative->register();
            $attribute->register();
        }

        return new WpRouteAccessReport($router, $imperative, $attribute, $kernel, new AccessRequirementReader());
    }
}

/** @internal */
final class ReportAdminController
{
    #[Auth(capabilities: ['reports.view'])]
    public function index(): void {}

    public function open(): void {}

    #[Auth(login: false)]
    #[Csrf(disabled: true)]
    public function hook(): void {}
}

/** @internal */
final class ReportListedController implements RestControllerInterface
{
    public function routes(): array
    {
        return [new RestRoute('/items/(?P<id>\d+)', 'GET', 'show')];
    }

    #[Auth(capabilities: ['items.view'])]
    public function show(): void {}
}

/** @internal */
final class ReportAttributeController
{
    #[RouteAttribute('/status')]
    #[Auth(login: false)]
    public function status(): void {}
}

/** @internal */
final class ReportDirectController
{
    #[Auth(capabilities: ['items.edit'])]
    public function go(): void {}
}
