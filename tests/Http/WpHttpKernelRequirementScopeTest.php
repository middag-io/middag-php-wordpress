<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Auth\CapabilityReference;
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Contract\CapabilityDefinitionInterface;
use Middag\Framework\Http\EventListener\RouteAccessListener;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\CapabilityDefinitionLocator;
use Middag\WordPress\Http\RequirementResolver;
use Middag\WordPress\Security\WpCapabilityChecker;
use Middag\WordPress\Security\WpCapabilityMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * WP-005 on admin pages: the kernel's access listener reads the joined
 * `#[Auth]` of the action and the WordPress capability checker resolves the
 * object id of each requirement (requirement option, definition option,
 * declaration scope), with the plugin's definition locator. Each test drives
 * `RouteAccessListener` on a controller event, as the plugin's kernel does on
 * a page, and reads which `current_user_can()` calls were made.
 *
 * @internal
 */
#[CoversClass(WpCapabilityChecker::class)]
#[CoversClass(RequirementResolver::class)]
final class WpHttpKernelRequirementScopeTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
        $GLOBALS['__wp_test_logged_in'] = true;
        $GLOBALS['__wp_test_user_id'] = 7;
        $GLOBALS['__wp_test_caps'] = ['acme_edit_order' => true, 'acme_view_order' => true, 'acme_manage' => true];
        $GLOBALS['__wp_test_cap_calls'] = [];
    }

    protected function tearDown(): void
    {
        unset(
            $GLOBALS['__wp_test_did_action'],
            $GLOBALS['__wp_test_options'],
            $GLOBALS['__wp_test_logged_in'],
            $GLOBALS['__wp_test_user_id'],
            $GLOBALS['__wp_test_caps'],
            $GLOBALS['__wp_test_cap_calls'],
        );
    }

    #[Test]
    public function anAncestorDeclarationKeepsItsOwnInstanceId(): void
    {
        self::assertTrue($this->page(ScopeChildController::class, 'edit'));
        self::assertSame(['acme_edit_order' => [9], 'acme_view_order' => [5]], $this->calls());
    }

    #[Test]
    public function aDeclarationWithoutAnInstanceIdIsAGlobalCheck(): void
    {
        self::assertTrue($this->page(ScopeUnscopedChildController::class, 'edit'));
        self::assertSame(['acme_edit_order' => [9], 'acme_view_order' => []], $this->calls());
    }

    #[Test]
    public function objectIdSourceOrderIsRequirementOptionThenDefinitionOptionThenDeclaration(): void
    {
        // The requirement's option wins over its definition's and the declaration's.
        self::assertTrue($this->page(ScopeSourceController::class, 'requirementOption'));
        self::assertSame(['acme_edit_order' => [3]], $this->calls());

        // Without one, the definition's option wins over the declaration's.
        $GLOBALS['__wp_test_cap_calls'] = [];
        self::assertTrue($this->page(ScopeSourceController::class, 'definitionOption'));
        self::assertSame(['acme_edit_order' => [4]], $this->calls());

        // Without either, the declaration's instance id.
        $GLOBALS['__wp_test_cap_calls'] = [];
        self::assertTrue($this->page(ScopeSourceController::class, 'declaration'));
        self::assertSame(['acme_edit_order' => [9]], $this->calls());
    }

    #[Test]
    public function aRequirementSetOutsideTheJoinIsAGlobalCheck(): void
    {
        // No declaration brought it, so it has no declaration scope.
        $requirement = new CapabilityRequirement(reference: new CapabilityReference('orders.edit'));
        self::assertNull($requirement->declarationScope());

        self::assertTrue($this->checker()->isGranted($requirement));
        self::assertSame(['acme_edit_order' => []], $this->calls());
    }

    #[Test]
    public function anObjectIdOfZeroIsAGlobalCheck(): void
    {
        self::assertTrue($this->page(ScopeZeroController::class, 'declared'));
        self::assertSame(['acme_edit_order' => []], $this->calls());

        // An option of 0 is global too, and does not fall back to the declaration's 9.
        $GLOBALS['__wp_test_cap_calls'] = [];
        self::assertTrue($this->page(ScopeZeroController::class, 'option'));
        self::assertSame(['acme_edit_order' => []], $this->calls());
    }

    #[Test]
    public function anInvalidInstanceIdIsDeniedWithoutACheck(): void
    {
        foreach (['nullOption', 'negativeOption', 'floatOption', 'textOption', 'negativeDeclaration', 'invalidDefinitionOption'] as $action) {
            $GLOBALS['__wp_test_cap_calls'] = [];

            self::assertFalse($this->page(ScopeInvalidController::class, $action), $action);
            self::assertSame([], $GLOBALS['__wp_test_cap_calls'], $action . ' never falls back to a lower source');
        }

        // An integer string counts.
        self::assertTrue($this->page(ScopeInvalidController::class, 'integerString'));
        self::assertSame(['acme_edit_order' => [12]], $this->calls());
    }

    #[Test]
    public function anUnbuildableDefinitionClassIsDenied(): void
    {
        self::assertFalse($this->page(ScopeUnbuildableController::class, 'alone'));
        self::assertSame([], $GLOBALS['__wp_test_cap_calls']);

        // Never skipped: a granted capability next to it does not open the page.
        self::assertFalse($this->page(ScopeUnbuildableController::class, 'withAnother'));
        self::assertSame(['acme_manage' => []], $this->calls(), 'the granted capability was checked, the unbuildable one denied');

        // Without a definition locator at all, the class is denied too.
        $GLOBALS['__wp_test_cap_calls'] = [];
        self::assertFalse($this->page(ScopeUnbuildableController::class, 'alone', withLocator: false));
        self::assertSame([], $GLOBALS['__wp_test_cap_calls']);
    }

    /**
     * Runs the kernel's access listener on the action, as on a page GET.
     * True when the controller is left in place (granted).
     */
    private function page(string $class, string $action, bool $withLocator = true): bool
    {
        $authenticator = new WpAuthenticator(new NullLogger());
        $gate = new AccessGate($authenticator, $this->checker($withLocator), AccessDefault::RequireLogin, new NullLogger());
        $listener = new RouteAccessListener($gate, new AccessRequirementReader(), $authenticator);
        $controller = [new $class(), $action];
        \assert(\is_callable($controller));

        $event = new ControllerEvent(RestKernelHarness::http(), $controller, Request::create('https://example.test/wp-admin/admin.php'), HttpKernelInterface::MAIN_REQUEST);
        $listener($event);

        return $event->getController() === $controller;
    }

    private function checker(bool $withLocator = true): WpCapabilityChecker
    {
        $map = new WpCapabilityMap(
            ['orders.edit' => 'acme_edit_order', 'orders.view' => 'acme_view_order', 'site.manage' => 'acme_manage'],
            ['acme_edit_order', 'acme_view_order', 'acme_manage'],
            ['orders.edit', 'orders.view'],
        );
        $locator = $withLocator ? new CapabilityDefinitionLocator(new ServiceLocator([
            ScopeOrderDefinition::class => static fn (): ScopeOrderDefinition => new ScopeOrderDefinition(),
            ScopeInvalidDefinition::class => static fn (): ScopeInvalidDefinition => new ScopeInvalidDefinition(),
        ])) : null;

        return new WpCapabilityChecker($map, new NullLogger(), $locator);
    }

    /**
     * The `current_user_can()` calls: capability => object id arguments.
     *
     * @return array<string, list<mixed>>
     */
    private function calls(): array
    {
        $calls = [];

        foreach ($GLOBALS['__wp_test_cap_calls'] as $call) {
            $calls[$call['capability']] = $call['args'];
        }

        ksort($calls);

        return $calls;
    }
}

/**
 * A definition of `orders.edit` whose own options name object 4.
 *
 * @internal
 */
final class ScopeOrderDefinition implements CapabilityDefinitionInterface
{
    public function capabilityReference(): CapabilityReference
    {
        return new CapabilityReference('orders.edit');
    }

    public function capabilityOptions(): array
    {
        return ['instanceid' => 4];
    }
}

/**
 * A definition whose own `instanceid` option is not an object id.
 *
 * @internal
 */
final class ScopeInvalidDefinition implements CapabilityDefinitionInterface
{
    public function capabilityReference(): CapabilityReference
    {
        return new CapabilityReference('orders.edit');
    }

    public function capabilityOptions(): array
    {
        return ['instanceid' => 'abc'];
    }
}

/**
 * A definition class that no locator holds and that cannot be built without
 * arguments.
 *
 * @internal
 */
final readonly class ScopeUnbuildableDefinition implements CapabilityDefinitionInterface
{
    public function __construct(private string $key) {}

    public function capabilityReference(): CapabilityReference
    {
        return new CapabilityReference($this->key);
    }

    public function capabilityOptions(): array
    {
        return [];
    }
}

/**
 * @internal
 */
#[Auth(capabilities: ['orders.view'], instanceId: 5)]
abstract class ScopeParentController {}

/**
 * @internal
 */
final class ScopeChildController extends ScopeParentController
{
    #[Auth(capabilities: ['orders.edit'], instanceId: 9)]
    public function edit(): void {}
}

/**
 * @internal
 */
#[Auth(capabilities: ['orders.view'])]
abstract class ScopeUnscopedParentController {}

/**
 * @internal
 */
final class ScopeUnscopedChildController extends ScopeUnscopedParentController
{
    #[Auth(capabilities: ['orders.edit'], instanceId: 9)]
    public function edit(): void {}
}

/**
 * @internal
 */
final class ScopeSourceController
{
    #[Auth(instanceId: 9, requirements: [new CapabilityRequirement(definitionClass: ScopeOrderDefinition::class, options: ['instanceid' => 3])])]
    public function requirementOption(): void {}

    #[Auth(instanceId: 9, requirements: [ScopeOrderDefinition::class])]
    public function definitionOption(): void {}

    #[Auth(capabilities: ['orders.edit'], instanceId: 9)]
    public function declaration(): void {}
}

/**
 * @internal
 */
final class ScopeZeroController
{
    #[Auth(capabilities: ['orders.edit'], instanceId: 0)]
    public function declared(): void {}

    #[Auth(instanceId: 9, requirements: [new CapabilityRequirement(reference: new CapabilityReference('orders.edit'), options: ['instanceid' => 0])])]
    public function option(): void {}
}

/**
 * @internal
 */
final class ScopeInvalidController
{
    #[Auth(instanceId: 9, requirements: [new CapabilityRequirement(definitionClass: ScopeOrderDefinition::class, options: ['instanceid' => null])])]
    public function nullOption(): void {}

    #[Auth(instanceId: 9, requirements: [new CapabilityRequirement(reference: new CapabilityReference('orders.edit'), options: ['instanceid' => -1])])]
    public function negativeOption(): void {}

    #[Auth(instanceId: 9, requirements: [new CapabilityRequirement(reference: new CapabilityReference('orders.edit'), options: ['instanceid' => 1.5])])]
    public function floatOption(): void {}

    #[Auth(instanceId: 9, requirements: [new CapabilityRequirement(reference: new CapabilityReference('orders.edit'), options: ['instanceid' => 'abc'])])]
    public function textOption(): void {}

    #[Auth(capabilities: ['orders.edit'], instanceId: -1)]
    public function negativeDeclaration(): void {}

    #[Auth(instanceId: 9, requirements: [ScopeInvalidDefinition::class])]
    public function invalidDefinitionOption(): void {}

    #[Auth(instanceId: 9, requirements: [new CapabilityRequirement(reference: new CapabilityReference('orders.edit'), options: ['instanceid' => '12'])])]
    public function integerString(): void {}
}

/**
 * @internal
 */
final class ScopeUnbuildableController
{
    #[Auth(requirements: [ScopeUnbuildableDefinition::class])]
    public function alone(): void {}

    #[Auth(capabilities: ['site.manage'], requirements: [ScopeUnbuildableDefinition::class])]
    public function withAnother(): void {}
}
