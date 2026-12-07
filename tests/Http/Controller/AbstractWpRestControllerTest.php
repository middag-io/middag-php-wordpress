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

use Symfony\Component\DependencyInjection\Container;
use Psr\Container\ContainerInterface;
use Middag\Framework\Http\Contract\ContainerAwareInterface;
use LogicException;
use Middag\WordPress\Http\Controller\AbstractWpRestController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Request;

/**
 * WP-04 inbound-boundary coverage: {@see AbstractWpRestController}'s sanitized
 * scalar readers route request input through the Sanitize seam before the
 * controller sees it (delegation proven via the behavioral WP stubs).
 *
 * @internal
 */
#[CoversClass(AbstractWpRestController::class)]
final class AbstractWpRestControllerTest extends TestCase
{
    private object $controller;

    protected function setUp(): void
    {
        // Concrete subclass exposing the protected sanitize helpers under test.
        $this->controller = new class extends AbstractWpRestController {
            public function text(Request $r, string $k, string $d = ''): string
            {
                return $this->sanitizedText($r, $k, $d);
            }

            public function key(Request $r, string $k, string $d = ''): string
            {
                return $this->sanitizedKey($r, $k, $d);
            }

            public function email(Request $r, string $k, string $d = ''): string
            {
                return $this->sanitizedEmail($r, $k, $d);
            }

            public function textarea(Request $r, string $k, string $d = ''): string
            {
                return $this->sanitizedTextarea($r, $k, $d);
            }

            public function html(Request $r, string $k, string $d = ''): string
            {
                return $this->sanitizedHtml($r, $k, $d);
            }
        };
    }

    #[Test]
    public function sanitizedTextStripsMarkupFromInboundScalar(): void
    {
        $request = $this->post(['name' => '<script>steal()</script>Ada']);

        $clean = $this->controller->text($request, 'name');

        self::assertStringNotContainsString('<script>', $clean);
        self::assertSame('steal()Ada', $clean);
    }

    #[Test]
    public function sanitizedKeyNormalizesAnInboundSlug(): void
    {
        $request = $this->post(['slug' => 'My Post!!']);

        self::assertSame('mypost', $this->controller->key($request, 'slug'));
    }

    #[Test]
    public function sanitizedEmailReturnsCleanAddressOrDefault(): void
    {
        $valid = $this->post(['email' => 'user@example.com']);
        self::assertSame('user@example.com', $this->controller->email($valid, 'email'));

        $invalid = $this->post(['email' => 'nope']);
        self::assertSame('fallback@x.test', $this->controller->email($invalid, 'email', 'fallback@x.test'));
    }

    #[Test]
    public function sanitizedTextareaPreservesNewlinesWhileStrippingTags(): void
    {
        $request = $this->post(['body' => "para one<script>x</script>\npara two"]);

        $clean = $this->controller->textarea($request, 'body');

        self::assertStringNotContainsString('<script>', $clean);
        self::assertStringContainsString("\n", $clean);
    }

    #[Test]
    public function sanitizedHtmlFiltersAgainstThePostAllowlist(): void
    {
        $request = $this->post(['content' => '<strong>ok</strong><script>bad</script>']);

        $clean = $this->controller->html($request, 'content');

        self::assertStringContainsString('<strong>ok</strong>', $clean);
        self::assertStringNotContainsString('<script>', $clean);
    }

    #[Test]
    public function missingScalarReturnsTheProvidedDefault(): void
    {
        $request = $this->post([]);

        self::assertSame('def', $this->controller->text($request, 'absent', 'def'));
        self::assertSame('', $this->controller->key($request, 'absent'));
    }

    #[Test]
    public function nonStringParamReturnsTheDefaultWithoutSanitizing(): void
    {
        $request = $this->post(['n' => ['array', 'value']]);

        self::assertSame('fallback', $this->controller->text($request, 'n', 'fallback'));
    }

    #[Test]
    public function aQueryKeyIsNotReadAsAPayloadField(): void
    {
        $request = Request::create('/wp-json/acme/v1/x?name=query', 'POST', ['name' => 'body']);

        self::assertSame('body', $this->controller->text($request, 'name'));
        self::assertSame('def', $this->controller->text(Request::create('/wp-json/acme/v1/x?name=query', 'POST'), 'name', 'def'));
    }

    #[Test]
    public function hasNoPermissionMembers(): void
    {
        $class = new ReflectionClass(AbstractWpRestController::class);

        self::assertNull($class->getConstructor());

        foreach (['permissionCheck', 'adminPermissionCheck', 'publicPermissionCheck', 'route', 'getUser', 'registerRoutes'] as $member) {
            self::assertFalse($class->hasMethod($member), $member);
        }

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            self::assertSame('setContainer', $method->getName(), 'the container role is the only public member of the REST base');
        }
    }

    #[Test]
    public function implementsTheContainerRoleOnly(): void
    {
        // FW-014: the container role and no other; no request role, because
        // the REST stack hands the request, and no permission member.
        self::assertSame([ContainerAwareInterface::class], (new ReflectionClass(AbstractWpRestController::class))->getInterfaceNames());

        $controller = new class extends AbstractWpRestController {
            public function exposed(): ContainerInterface
            {
                return $this->container();
            }
        };
        $first = new Container();
        $second = new Container();

        self::assertNull($controller->setContainer($first));
        self::assertSame($first, $controller->setContainer($second), 'returns the previous container, as the framework base does');
        self::assertSame($second, $controller->exposed());
    }

    #[Test]
    public function aControllerWithoutAContainerSaysSo(): void
    {
        $controller = new class extends AbstractWpRestController {
            public function exposed(): ContainerInterface
            {
                return $this->container();
            }
        };

        $this->expectException(LogicException::class);
        $controller->exposed();
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(array $body): Request
    {
        return Request::create('/wp-json/acme/v1/x', 'POST', $body);
    }
}
