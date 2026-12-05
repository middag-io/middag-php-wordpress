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

use InvalidArgumentException;
use Middag\WordPress\Http\Routing\WpRouter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Exception\MissingMandatoryParametersException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;

/**
 * @internal
 */
#[CoversClass(WpRouter::class)]
final class WpRouterGenerateUrlTest extends TestCase
{
    private WpRouter $router;

    protected function setUp(): void
    {
        $this->router = new WpRouter();
        $this->router->register('things_show', '/things/{id}', FixtureRoutedController::class, 'show', ['id' => '[0-9]+']);
    }

    #[Test]
    public function anUnknownRouteThrowsInsteadOfReturningAFallback(): void
    {
        $this->expectException(RouteNotFoundException::class);

        $this->router->generateUrl('route_that_does_not_exist');
    }

    #[Test]
    public function aMissingMandatoryParameterThrows(): void
    {
        $this->expectException(MissingMandatoryParametersException::class);

        $this->router->generateUrl('things_show');
    }

    #[Test]
    public function aParameterOutsideItsRequirementThrows(): void
    {
        $this->expectException(InvalidParameterException::class);

        $this->router->generateUrl('things_show', ['id' => 'abc']);
    }

    #[Test]
    public function generateThrowsForAnUnknownRoute(): void
    {
        $this->expectException(RouteNotFoundException::class);

        $this->router->generate('nope');
    }

    #[Test]
    public function generateThrowsForAParameterOutsideItsRequirement(): void
    {
        $this->expectException(InvalidParameterException::class);

        $this->router->generate('things_show', ['id' => 'abc']);
    }

    #[Test]
    public function generateThrowsForAMissingMandatoryParameter(): void
    {
        $this->expectException(MissingMandatoryParametersException::class);

        $this->router->generate('things_show');
    }

    #[Test]
    public function generationNeverReturnsAnEmptyString(): void
    {
        $this->router->register('home', '/', FixtureRoutedController::class, 'index');

        self::assertSame('/', $this->router->generateUrl('home'));
        self::assertNotSame('', $this->router->generateUrl('things_show', ['id' => 1]));
    }

    #[Test]
    public function anAbsoluteUrlUsesTheSchemeAndHostOfTheContext(): void
    {
        $this->router->setContext(new RequestContext('', 'GET', 'shop.example', 'https'));

        self::assertSame(
            'https://shop.example/things/5',
            $this->router->generateUrl('things_show', ['id' => 5], UrlGeneratorInterface::ABSOLUTE_URL),
        );
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function theContextBuiltAtConstructionTakesTheStoredSiteurl(): void
    {
        // admin_url() answers another origin: the router must not read it,
        // because it goes through is_ssl() and the admin_url/site_url filters.
        require_once __DIR__ . '/Fixture/admin_url.php';
        $GLOBALS['__wp_test_options'] = ['siteurl' => 'https://site.example:8443/wp', 'home' => 'https://home.example'];

        $router = new WpRouter();
        $router->register('things_show', '/things/{id}', FixtureRoutedController::class, 'show');

        self::assertSame(
            'https://site.example:8443/things/9',
            $router->generateUrl('things_show', ['id' => 9], UrlGeneratorInterface::ABSOLUTE_URL),
        );
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function aForgedHostHeaderDoesNotReachTheDefaultContext(): void
    {
        $_SERVER['HTTP_HOST'] = 'attacker.test';
        $_SERVER['SERVER_NAME'] = 'attacker.test';
        $_SERVER['HTTP_X_FORWARDED_HOST'] = 'attacker.test';
        $GLOBALS['__wp_test_options'] = ['siteurl' => 'http://site.example/wp'];

        $router = new WpRouter();
        $router->register('things_show', '/things/{id}', FixtureRoutedController::class, 'show');

        self::assertSame(
            'http://site.example/things/9',
            $router->generateUrl('things_show', ['id' => 9], UrlGeneratorInterface::ABSOLUTE_URL),
        );
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function aTlsProxyWithIsSslFalseKeepsTheStoredHttpsScheme(): void
    {
        require_once __DIR__ . '/../../stubs/wp-request-stubs.php';
        // Behind a TLS-terminating proxy WordPress sees plain HTTP: is_ssl() is false.
        $GLOBALS['__wp_test_is_ssl'] = false;
        unset($_SERVER['HTTPS']);
        $_SERVER['SERVER_PORT'] = '80';
        $GLOBALS['__wp_test_options'] = ['siteurl' => 'https://site.example'];

        $router = new WpRouter();
        $router->register('things_show', '/things/{id}', FixtureRoutedController::class, 'show');

        self::assertFalse(is_ssl());
        self::assertSame(
            'https://site.example/things/9',
            $router->generateUrl('things_show', ['id' => 9], UrlGeneratorInterface::ABSOLUTE_URL),
        );
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function anUnusableStoredSiteurlKeepsTheNeutralContext(): void
    {
        $GLOBALS['__wp_test_options'] = ['siteurl' => 'not a url'];

        $context = (new WpRouter())->getContext();

        self::assertSame('localhost', $context->getHost());
        self::assertSame('http', $context->getScheme());
    }

    #[Test]
    public function aNetworkPathReferenceThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->router->generateUrl('things_show', ['id' => 1], UrlGeneratorInterface::NETWORK_PATH);
    }
}
