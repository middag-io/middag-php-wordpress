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

use LogicException;
use Middag\WordPress\Admin\AdminRouteRegistrar;
use Middag\WordPress\Admin\MenuPage;
use Middag\WordPress\Admin\SubMenuPage;
use Middag\WordPress\Tests\Runtime\Fixture\AdminKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;

/**
 * WP-008 rule 23, "Route belongs to its page": the `page` and `route` query
 * values are user input, so a page's key never opens a route of another page.
 * The fixture's pages are the main page on `/` (`things.view`), `things` on
 * `/things` (`things.view`) and `reports` on `/things/report`
 * (`things.report`).
 *
 * @internal
 */
#[CoversClass(AdminRouteRegistrar::class)]
final class AdminRouteBindingTest extends AdminEntryTestCase
{
    private const string THINGS = 'admin-fixture-things';

    private const string REPORTS = 'admin-fixture-reports';

    private const string MAIN = 'admin-fixture';

    #[Test]
    public function aRouteOfAnotherPageAnswersTheSame404AsAMissingRoute(): void
    {
        // Only the things page's key: the reports page's open route (no
        // #[Auth] of its own) is protected by the reports key alone.
        $this->grant('things.view');

        $foreign = $this->answer(self::THINGS, '/things/report/open');
        $missing = $this->answer(self::THINGS, '/nowhere');
        $missingUnderTheOtherBase = $this->answer(self::THINGS, '/things/report/nowhere');
        $throughTheMainPage = $this->answer(self::MAIN, '/things/report/open');

        self::assertSame(404, $foreign['status']);
        self::assertSame([], $foreign['ran']);
        self::assertSame([], $foreign['fallback']);
        self::assertTrue($foreign['ended']);
        self::assertSame($missing, $foreign);
        self::assertSame($missingUnderTheOtherBase, $foreign);
        self::assertSame($throughTheMainPage, $foreign);

        // The 404 of a path of the page itself that no route takes, for a
        // method the fallback never serves, is the same response too.
        self::assertSame($this->answer(self::THINGS, '/things/nowhere', 'POST'), $this->answer(self::THINGS, '/things/report/open', 'POST'));

        // The body and the Vary header are the kernel's own 404's.
        $kernel = $this->kernelAnswer();
        self::assertSame(404, $kernel->getStatusCode());
        self::assertSame($kernel->getContent(), $foreign['body']);
        self::assertSame($kernel->headers->all('vary'), $foreign['headers']['Vary'] ?? null);

        // The holder of the reports key reaches the route through its page.
        $GLOBALS['__wp_test_caps'] = [];
        $this->grant('things.report');
        $own = $this->answer(self::REPORTS, '/things/report/open');

        self::assertSame(200, $own['status']);
        self::assertSame(['report_open'], $own['ran']);
        self::assertSame('<p>report open</p>', $own['body']);
    }

    #[Test]
    public function anUnsafeRequestToARouteOfAnotherPageAnswersTheSame404(): void
    {
        $this->grant('things.view');

        $foreign = $this->answer(self::THINGS, '/things/report/open', 'POST');
        $missing = $this->answer(self::THINGS, '/nowhere', 'POST');

        self::assertSame(404, $foreign['status']);
        self::assertSame([], $foreign['ran']);
        self::assertSame($missing, $foreign);

        $GLOBALS['__wp_test_caps'] = [];
        $this->grant('things.report');
        $own = $this->answer(self::REPORTS, '/things/report/open', 'POST');

        self::assertSame(200, $own['status']);
        self::assertSame(['report_open'], $own['ran']);
    }

    #[Test]
    public function theFallbackServesOnlyThePathsOfItsOwnPage(): void
    {
        $this->grant('things.view', 'things.report');

        $foreign = $this->answer(self::THINGS, '/things/report/nowhere');
        $missing = $this->answer(self::THINGS, '/nowhere');

        self::assertSame(404, $foreign['status']);
        self::assertSame([], $foreign['fallback']);
        self::assertSame($missing, $foreign);

        // The reports page's fallback serves the same path.
        $own = $this->answer(self::REPORTS, '/things/report/nowhere');

        self::assertSame(200, $own['status']);
        self::assertSame([[self::REPORTS, '/things/report/nowhere']], $own['fallback']);
    }

    #[Test]
    public function aRouteOfAnotherPageIsAnswered404BeforeTheGate(): void
    {
        // A subscriber: the gate would refuse with 403, yet a route of another
        // page answers 404, so the order tells nothing either.
        self::assertSame(403, $this->answer(self::THINGS, '/things/open')['status']);
        self::assertSame(404, $this->answer(self::THINGS, '/things/report/open')['status']);

        // Logged out: 401 on the page's own route, 404 on another page's.
        $GLOBALS['__wp_test_logged_in'] = false;
        $GLOBALS['__wp_test_user_id'] = 0;

        self::assertSame(401, $this->answer(self::THINGS, '/things/open')['status']);
        self::assertSame(404, $this->answer(self::THINGS, '/things/report/open')['status']);
        self::assertSame(404, $this->answer(self::THINGS, '/things/report/open', 'POST')['status']);
    }

    #[Test]
    public function aRouteBaseOwnsItsPathsOnASegmentBoundary(): void
    {
        $this->grant('things.view');

        // `/things` does not own `/thingsx`; the main page on `/` does.
        $notOwned = $this->answer(self::THINGS, '/thingsx');
        self::assertSame(404, $notOwned['status']);
        self::assertSame([], $notOwned['ran']);

        $owned = $this->answer(self::MAIN, '/thingsx');
        self::assertSame(200, $owned['status']);
        self::assertSame(['things_x'], $owned['ran']);
    }

    #[Test]
    public function theMainPageOnTheRootDoesNotOwnSubPageRoutes(): void
    {
        $this->grant('things.view', 'things.report');

        foreach (['/things', '/things/open', '/things/report', '/things/report/open'] as $route) {
            $answer = $this->answer(self::MAIN, $route);

            self::assertSame(404, $answer['status'], $route);
            self::assertSame([], $answer['ran'], $route);
            self::assertSame([], $answer['fallback'], $route);
        }

        // The longest route base decides: `/things/report` is the reports
        // page's, not the things page's.
        self::assertSame(404, $this->answer(self::THINGS, '/things/report')['status']);
        self::assertSame(['report'], $this->answer(self::REPORTS, '/things/report')['ran']);
        self::assertSame(['open'], $this->answer(self::THINGS, '/things/open')['ran']);
    }

    #[Test]
    public function aPatternOfAnotherPageThatReachesIntoTheBaseIsNotServed(): void
    {
        // `/things/{group}/{id}/detail` belongs to the things page; the path
        // `/things/report/1/detail` lies under the reports base, so neither
        // page serves it.
        $this->grant('things.report');
        $answer = $this->answer(self::REPORTS, '/things/report/1/detail');

        self::assertSame(404, $answer['status']);
        self::assertSame([], $answer['ran']);
        self::assertSame($this->answer(self::REPORTS, '/nowhere'), $answer);

        $this->grant('things.view');
        self::assertSame(404, $this->answer(self::THINGS, '/things/report/1/detail')['status']);
        self::assertSame(['detail'], $this->answer(self::THINGS, '/things/a/1/detail')['ran']);
    }

    #[Test]
    public function thePathIsBoundAsTheMatcherReadsIt(): void
    {
        $this->grant('things.view');

        // The matcher decodes the path once: an encoded segment that decodes
        // to the reports base belongs to the reports page.
        // That holds for a path that matches no route too: the things page's
        // fallback never serves it.
        foreach (['/things/%72eport/open', '/things%2Freport/open', '/things/%72eport/nowhere'] as $route) {
            $answer = $this->answer(self::THINGS, $route);

            self::assertSame(404, $answer['status'], $route);
            self::assertSame([], $answer['ran'], $route);
            self::assertSame([], $answer['fallback'], $route);
        }

        // No other spelling reaches the reports route through the things
        // page: the binding and the matcher compare the same string exactly.
        foreach (['/things/../things/report/open', '/things//report/open', '/Things/report/open', '/things/report/open/'] as $route) {
            $answer = $this->answer(self::THINGS, $route);

            self::assertNotContains('report_open', $answer['ran'], $route);
        }
    }

    #[Test]
    public function aRouteValueThatNamesTheScriptIsNotReadAsAnotherPath(): void
    {
        // A real server shape: Symfony strips a base URL that ends in the
        // script's name, or the script's directory, from the request URI.
        // The routed request reads the route value itself, so each of these
        // is the path it spells, never the path after the strip; a value the
        // request would read as another path answers the 404.
        $this->grant('things.view', 'things.report');

        foreach ([
            [self::THINGS, '/zzz/wp-admin/admin.php/things/open'],
            [self::REPORTS, '/things/x/wp-admin/admin.php/things/report'],
            [self::REPORTS, '/wp-admin/things/report'],
            [self::THINGS, '/wp-admin/admin.php'],
            // The request reads the part before a query mark or a fragment.
            [self::THINGS, '/things/open?x=1'],
            [self::THINGS, '/things/open#x'],
        ] as [$page, $route]) {
            $answer = $this->answer($page, $route);

            self::assertSame(404, $answer['status'], $route);
            self::assertSame([], $answer['ran'], $route);
            self::assertSame([], $answer['fallback'], $route);
            self::assertSame($this->answer($page, '/nowhere'), $answer, $route);
        }

        // The main page owns `/wp-admin/admin.php` as a path like any other:
        // its fallback receives that path, not `/`.
        self::assertSame([[self::MAIN, '/wp-admin/admin.php']], $this->answer(self::MAIN, '/wp-admin/admin.php')['fallback']);
    }

    #[Test]
    public function pagesOnOneRouteBaseShareTheKey(): void
    {
        AdminKernel::init();

        try {
            $this->registrar()->register(
                new MenuPage('Admin fixture', 'Admin fixture', 'things.view', routeBase: '/things'),
                [new SubMenuPage('other', 'Other', 'Other', '/things/', 'things.report')],
            );
            self::fail('Two route bases that own the same paths under different keys must fail the registration.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString('own the same route base "/things"', $logicException->getMessage());
        }

        self::assertSame([], $GLOBALS['__wp_test_admin_menus']);
        self::assertSame([], $GLOBALS['__wp_test_admin_submenus']);

        // The same key on the same base is one area under one key.
        $this->registrar()->register(
            new MenuPage('Admin fixture', 'Admin fixture', 'things.view', routeBase: '/things'),
            [new SubMenuPage('other', 'Other', 'Other', '/things/')],
        );

        self::assertCount(2, $this->registrar()->pageHookSuffixes());
    }
}
