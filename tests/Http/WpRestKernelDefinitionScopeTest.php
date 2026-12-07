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
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\CapabilityDefinitionLocator;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Security\WpCapabilityChecker;
use Middag\WordPress\Security\WpCapabilityMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;

require_once __DIR__ . '/../stubs/wp-request-stubs.php';

/**
 * WP-005 on REST routes: the permission callback checks a requirement with
 * the object id of its highest source (requirement option, definition
 * option, the declaring `#[Auth]`), the definition of a definition class
 * coming from the plugin's definition locator.
 *
 * @internal
 */
#[CoversClass(WpRestKernel::class)]
#[CoversClass(WpCapabilityChecker::class)]
final class WpRestKernelDefinitionScopeTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
        $GLOBALS['__wp_test_logged_in'] = true;
        $GLOBALS['__wp_test_user_id'] = 7;
        $GLOBALS['__wp_test_caps'] = ['acme_edit_order' => true];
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
    public function objectIdSourceOrderIsRequirementOptionThenDefinitionOptionThenDeclaration(): void
    {
        // The requirement's option wins over its definition's and the declaration's.
        self::assertSame([3], $this->authorizedWith('requirementOption'));

        // Without one, the definition's option wins over the declaration's.
        self::assertSame([4], $this->authorizedWith('definitionOption'));

        // A definition object carries its options the same way.
        self::assertSame([4], $this->authorizedWith('definitionObject'));

        // Without either, the declaring #[Auth]'s instance id.
        self::assertSame([9], $this->authorizedWith('declaration'));
    }

    /**
     * Runs the permission callback on the action, which must grant, and
     * returns the object id arguments of its single capability check.
     *
     * @return list<mixed>
     */
    private function authorizedWith(string $action): array
    {
        $GLOBALS['__wp_test_cap_calls'] = [];

        self::assertTrue($this->kernel()->authorize(RestDefinitionScopeController::class, $action, new ConfigurableRestRequest()), $action);
        self::assertCount(1, $GLOBALS['__wp_test_cap_calls'], $action);
        self::assertSame('acme_edit_order', $GLOBALS['__wp_test_cap_calls'][0]['capability'], $action);

        return $GLOBALS['__wp_test_cap_calls'][0]['args'];
    }

    private function kernel(): WpRestKernel
    {
        $authenticator = new WpAuthenticator(new NullLogger());
        $checker = new WpCapabilityChecker(
            new WpCapabilityMap(['orders.edit' => 'acme_edit_order'], ['acme_edit_order'], ['orders.edit']),
            new NullLogger(),
            new CapabilityDefinitionLocator(new ServiceLocator([
                RestOrderDefinition::class => static fn (): RestOrderDefinition => new RestOrderDefinition(),
            ])),
        );

        return new WpRestKernel(
            RestKernelHarness::http(),
            new AccessGate($authenticator, $checker, AccessDefault::RequireLogin, new NullLogger()),
            new AccessRequirementReader(),
            new WpRequestFactory(false, $authenticator),
            new NullLogger(),
            $checker,
            $authenticator,
        );
    }
}

/**
 * A definition of `orders.edit` whose own options name object 4.
 *
 * @internal
 */
final class RestOrderDefinition implements CapabilityDefinitionInterface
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
 * @internal
 */
final class RestDefinitionScopeController
{
    #[Auth(instanceId: 9, requirements: [new CapabilityRequirement(definitionClass: RestOrderDefinition::class, options: ['instanceid' => 3])])]
    public function requirementOption(): void {}

    #[Auth(instanceId: 9, requirements: [RestOrderDefinition::class])]
    public function definitionOption(): void {}

    #[Auth(instanceId: 9, requirements: [new RestOrderDefinition()])]
    public function definitionObject(): void {}

    #[Auth(capabilities: ['orders.edit'], instanceId: 9)]
    public function declaration(): void {}
}
