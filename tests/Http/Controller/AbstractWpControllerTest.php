<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Controller;

use LogicException;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\WordPress\Http\Controller\AbstractWpController;
use Middag\WordPress\Http\Inertia\InertiaAdapter;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Tests\Http\Inertia\InertiaHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page-controller base (WP-001): render() returns the response the
 * subscribed InertiaAdapter builds, and the base carries no access member.
 *
 * @internal
 */
#[CoversClass(AbstractWpController::class)]
final class AbstractWpControllerTest extends TestCase
{
    use InertiaHarness;

    #[Test]
    public function renderReturnsAResponse(): void
    {
        $adapter = $this->serve(new WpComponentContext('middag', '5.0.0'), ['X-Inertia' => 'true']);

        $controller = $this->controller();
        $controller->setContainer($this->containerWith($adapter));

        ob_start();
        $response = $controller->show('Dashboard', ['greeting' => 'hi']);
        self::assertSame('', ob_get_clean(), 'nothing is emitted');

        $page = self::page($response);
        self::assertSame('Dashboard', $page['component']);
        self::assertSame('hi', $page['props']['greeting']);
    }

    #[Test]
    public function getSubscribedServicesAddsTheInertiaAdapter(): void
    {
        self::assertSame('?' . InertiaAdapter::class, AbstractWpController::getSubscribedServices()[InertiaAdapter::class] ?? null);
    }

    #[Test]
    public function renderThrowsWhenNoInertiaAdapterIsSubscribed(): void
    {
        $controller = $this->controller();
        $controller->setContainer($this->emptyContainer());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(InertiaAdapter::class);
        $controller->show('Dashboard');
    }

    #[Test]
    public function extendsTheFrameworkControllerBase(): void
    {
        // WP-001 rule 1: the page base extends the framework base and adds no
        // role of its own; its interfaces are the framework base's.
        $class = new ReflectionClass(AbstractWpController::class);

        self::assertSame(AbstractController::class, $class->getParentClass()?->getName());
        $own = $class->getInterfaceNames();
        $framework = (new ReflectionClass(AbstractController::class))->getInterfaceNames();
        sort($own);
        sort($framework);
        self::assertSame($framework, $own);
    }

    #[Test]
    public function inheritsTheFinalContainerAccessor(): void
    {
        // WP-001 rule 1: no private container() of its own; the framework's
        // final accessor is the one a page controller reads.
        $method = (new ReflectionClass(AbstractWpController::class))->getMethod('container');

        self::assertSame(AbstractController::class, $method->getDeclaringClass()->getName());
        self::assertTrue($method->isFinal());
        self::assertTrue($method->isProtected());
    }

    #[Test]
    public function hasNoAccessMember(): void
    {
        $reflection = new ReflectionClass(AbstractWpController::class);

        foreach ($reflection->getInterfaceNames() as $interface) {
            self::assertStringNotContainsString('CapabilityRequirementAware', $interface);
        }

        foreach (['setRequireLogin', 'setRequireCapabilities', 'setRequireCapabilityRequirements', 'beginRouteAuthorization', 'completeRouteAuthorization'] as $member) {
            self::assertFalse($reflection->hasMethod($member), $member);
        }

        foreach ($reflection->getMethods() as $method) {
            if ($method->getDeclaringClass()->getName() === AbstractWpController::class) {
                self::assertDoesNotMatchRegularExpression('/require|capabilit|login|nonce|deny/i', $method->getName());
            }
        }
    }

    private function controller(): AbstractWpController
    {
        return new class extends AbstractWpController {
            /** @param array<string, mixed> $props */
            public function show(string $component, array $props = []): Response
            {
                return $this->render($component, $props);
            }
        };
    }

    private function containerWith(InertiaAdapter $adapter): ContainerInterface
    {
        return new readonly class($adapter) implements ContainerInterface {
            public function __construct(private InertiaAdapter $adapter) {}

            public function get(string $id): mixed
            {
                return $id === InertiaAdapter::class ? $this->adapter : null;
            }

            public function has(string $id): bool
            {
                return $id === InertiaAdapter::class;
            }
        };
    }

    private function emptyContainer(): ContainerInterface
    {
        return new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                return null;
            }

            public function has(string $id): bool
            {
                return false;
            }
        };
    }
}
