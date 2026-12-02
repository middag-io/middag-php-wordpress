<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Auth\CapabilityReference;
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Contract\CapabilityDefinitionInterface;
use Middag\WordPress\Http\Controller\AbstractWpController;
use Middag\WordPress\Http\WpHttpKernel;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionMethod;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use WpDieSignal;

/**
 * The page-controller base checks each joined #[Auth] requirement with the
 * object id of the declaration that brought it (its declaration scope), not
 * with the nearest declaration's instance id of the joined string surface.
 *
 * @internal
 */
#[CoversClass(WpHttpKernel::class)]
#[CoversClass(AbstractWpController::class)]
final class WpHttpKernelRequirementScopeTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_logged_in'] = true;
        $GLOBALS['__wp_test_caps'] = [];
        $GLOBALS['__wp_test_cap_calls'] = [];
        unset($GLOBALS['__wp_test_auth_redirected']);
    }

    protected function tearDown(): void
    {
        unset(
            $GLOBALS['__wp_test_logged_in'],
            $GLOBALS['__wp_test_caps'],
            $GLOBALS['__wp_test_cap_calls'],
            $GLOBALS['__wp_test_auth_redirected'],
        );
    }

    /**
     * @param list<array{capability: string, args: list<mixed>}> $expected
     */
    #[Test]
    #[DataProvider('scopedRoutes')]
    public function eachRequirementIsCheckedWithTheObjectIdOfItsOwnDeclaration(AbstractWpController $controller, string $action, array $expected): void
    {
        $GLOBALS['__wp_test_caps'] = ['edit_post' => true, 'edit_others_posts' => true, 'manage_options' => true, 'manage_reports' => true];

        $this->applyRouteAuth($controller, $action);

        self::assertEqualsCanonicalizing($expected, $GLOBALS['__wp_test_cap_calls']);
    }

    /**
     * @return iterable<string, array{0: AbstractWpController, 1: string, 2: list<array{capability: string, args: list<mixed>}>}>
     */
    public static function scopedRoutes(): iterable
    {
        // The ancestor class declares edit_post on post 7; the method declares
        // edit_others_posts on post 3. The joined string surface carries the
        // nearest instance id (3) for both.
        yield 'ancestor declaration with its own instance id' => [new ScopeChildController(), 'scopedMethod', [
            ['capability' => 'edit_others_posts', 'args' => [3]],
            ['capability' => 'edit_post', 'args' => [7]],
        ]];

        // An ancestor that declares no instance id is a global check, even under
        // a method that declares one.
        yield 'ancestor declaration without an instance id' => [new ScopeGlobalChildController(), 'globalAncestorMethod', [
            ['capability' => 'edit_post', 'args' => [5]],
            ['capability' => 'manage_options', 'args' => []],
        ]];

        // The requirement's own instanceid option wins over its declaration.
        yield 'requirement option over the declaration' => [new ScopeOptionsController(), 'optionMethod', [
            ['capability' => 'edit_post', 'args' => [9]],
        ]];

        // The definition's instanceid option wins over the declaration.
        yield 'definition option over the declaration' => [new ScopeOptionsController(), 'definitionMethod', [
            ['capability' => 'manage_reports', 'args' => [11]],
        ]];

        // A definition class is built and checked like a definition object.
        yield 'definition class' => [new ScopeOptionsController(), 'definitionClassMethod', [
            ['capability' => 'manage_reports', 'args' => [11]],
        ]];
    }

    #[Test]
    public function anAncestorCapabilityTheUserLacksOnItsOwnObjectIsDenied(): void
    {
        $GLOBALS['__wp_test_caps'] = ['edit_others_posts' => true];

        $this->expectException(WpDieSignal::class);

        $this->applyRouteAuth(new ScopeChildController(), 'scopedMethod');
    }

    #[Test]
    public function aDefinitionClassRequirementTheUserLacksIsDenied(): void
    {
        $GLOBALS['__wp_test_caps'] = [];

        $this->expectException(WpDieSignal::class);

        $this->applyRouteAuth(new ScopeOptionsController(), 'definitionClassMethod');
    }

    #[Test]
    public function aDefinitionClassThatCannotBeBuiltIsDenied(): void
    {
        $GLOBALS['__wp_test_caps'] = ['approve_quotes' => true];

        $this->expectException(WpDieSignal::class);

        $this->applyRouteAuth(new ScopeOptionsController(), 'needyDefinitionMethod');
    }

    #[Test]
    public function anInvalidInstanceIdOptionIsDeniedWithoutACheck(): void
    {
        $GLOBALS['__wp_test_caps'] = ['edit_post' => true];

        try {
            $this->applyRouteAuth(new ScopeOptionsController(), 'invalidOptionMethod');
            self::fail('An invalid instanceid option must deny the request.');
        } catch (WpDieSignal $wpDieSignal) {
            self::assertSame(403, $wpDieSignal->wpArgs['response'] ?? null);
            self::assertSame([], $GLOBALS['__wp_test_cap_calls']);
        }
    }

    #[Test]
    public function aCapabilityTheControllerAddsInsideTheActionIsStillCheckedAtOnce(): void
    {
        $GLOBALS['__wp_test_caps'] = ['edit_post' => true, 'edit_others_posts' => true];
        $controller = new ScopeChildController();

        $this->applyRouteAuth($controller, 'scopedMethod');

        $this->expectException(WpDieSignal::class);

        $controller->setRequireCapabilities(['manage_options']);
    }

    #[Test]
    public function aPublicRouteLeavesDirectChecksImmediate(): void
    {
        $GLOBALS['__wp_test_caps'] = [];
        $controller = new ScopeOptionsController();

        $this->applyRouteAuth($controller, 'publicMethod');

        $this->expectException(WpDieSignal::class);

        $controller->setRequireCapabilities(['manage_options']);
    }

    #[Test]
    public function aRequirementSetDirectlyIsCheckedAtOnceWithItsOwnObjectId(): void
    {
        $GLOBALS['__wp_test_caps'] = ['edit_post' => true];

        (new ScopeOptionsController())->setRequireCapabilityRequirements([
            new CapabilityRequirement(reference: new CapabilityReference('edit_post'), options: ['instanceid' => '12']),
        ]);

        self::assertSame([['capability' => 'edit_post', 'args' => [12]]], $GLOBALS['__wp_test_cap_calls']);
    }

    #[Test]
    public function aRequirementSetDirectlyAfterTheRouteIsAGlobalCheck(): void
    {
        $GLOBALS['__wp_test_caps'] = ['edit_others_posts' => true, 'edit_post' => true];
        $controller = new ScopeOptionsController();

        $this->applyRouteAuth($controller, 'nearestInstanceMethod');
        $GLOBALS['__wp_test_cap_calls'] = [];

        $controller->setRequireCapabilityRequirements([CapabilityRequirement::from('edit_post')]);

        self::assertSame([['capability' => 'edit_post', 'args' => []]], $GLOBALS['__wp_test_cap_calls']);
    }

    #[Test]
    public function aZeroInstanceIdOptionIsAGlobalCheck(): void
    {
        $GLOBALS['__wp_test_caps'] = ['edit_post' => true];

        (new ScopeOptionsController())->setRequireCapabilityRequirements([
            new CapabilityRequirement(reference: new CapabilityReference('edit_post'), options: ['instanceid' => 0]),
        ]);

        self::assertSame([['capability' => 'edit_post', 'args' => []]], $GLOBALS['__wp_test_cap_calls']);
    }

    /**
     * @param array<string, mixed> $options
     */
    #[Test]
    #[DataProvider('invalidInstanceIds')]
    public function anInvalidInstanceIdOptionSetDirectlyIsDenied(array $options): void
    {
        $GLOBALS['__wp_test_caps'] = ['edit_post' => true];

        try {
            (new ScopeOptionsController())->setRequireCapabilityRequirements([
                new CapabilityRequirement(reference: new CapabilityReference('edit_post'), options: $options),
            ]);
            self::fail('An invalid instanceid option must deny the request.');
        } catch (WpDieSignal) {
            self::assertSame([], $GLOBALS['__wp_test_cap_calls']);
        }
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function invalidInstanceIds(): iterable
    {
        yield 'null' => [['instanceid' => null]];

        yield 'negative' => [['instanceid' => -1]];

        yield 'negative string' => [['instanceid' => '-1']];

        yield 'float' => [['instanceid' => 1.5]];

        yield 'non-numeric string' => [['instanceid' => 'abc']];
    }

    private function applyRouteAuth(AbstractWpController $controller, string $method): void
    {
        $psr17 = new Psr17Factory();
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(false);
        $controller->setContainer($container);

        $kernel = new WpHttpKernel(
            $container,
            new RouteCollection(),
            new RequestContext(),
            new HttpFoundationFactory(),
            new PsrHttpFactory($psr17, $psr17, $psr17, $psr17),
        );

        (new ReflectionMethod($kernel, 'applyRouteAuth'))->invoke($kernel, $controller, $method);
    }
}

/**
 * @internal
 */
#[Auth(capabilities: ['edit_post'], instanceId: 7)]
abstract class ScopeParentController extends AbstractWpController {}

/**
 * @internal
 */
#[Auth(capabilities: ['manage_options'])]
abstract class ScopeGlobalParentController extends AbstractWpController {}

/**
 * @internal
 */
final class ScopeChildController extends ScopeParentController
{
    #[Auth(capabilities: ['edit_others_posts'], instanceId: 3)]
    public function scopedMethod(): void {}
}

/**
 * @internal
 */
final class ScopeGlobalChildController extends ScopeGlobalParentController
{
    #[Auth(capabilities: ['edit_post'], instanceId: 5)]
    public function globalAncestorMethod(): void {}
}

/**
 * @internal
 */
final class ScopeOptionsController extends AbstractWpController
{
    #[Auth(instanceId: 3, requirements: [new CapabilityRequirement(reference: new CapabilityReference('edit_post'), options: ['instanceid' => 9])])]
    public function optionMethod(): void {}

    #[Auth(instanceId: 3, requirements: [new ScopeReportsDefinition()])]
    public function definitionMethod(): void {}

    #[Auth(instanceId: 3, requirements: [ScopeReportsDefinition::class])]
    public function definitionClassMethod(): void {}

    #[Auth(requirements: [ScopeNeedyDefinition::class])]
    public function needyDefinitionMethod(): void {}

    #[Auth(instanceId: 3, requirements: [new CapabilityRequirement(reference: new CapabilityReference('edit_post'), options: ['instanceid' => 'abc'])])]
    public function invalidOptionMethod(): void {}

    #[Auth(login: false)]
    public function publicMethod(): void {}

    #[Auth(capabilities: ['edit_others_posts'], instanceId: 5)]
    public function nearestInstanceMethod(): void {}
}

/**
 * @internal
 */
final class ScopeReportsDefinition implements CapabilityDefinitionInterface
{
    public function capabilityReference(): CapabilityReference
    {
        return new CapabilityReference('manage_reports');
    }

    public function capabilityOptions(): array
    {
        return ['instanceid' => 11];
    }
}

/**
 * @internal
 */
final readonly class ScopeNeedyDefinition implements CapabilityDefinitionInterface
{
    public function __construct(private string $capability) {}

    public function capabilityReference(): CapabilityReference
    {
        return new CapabilityReference($this->capability);
    }

    public function capabilityOptions(): array
    {
        return [];
    }
}
