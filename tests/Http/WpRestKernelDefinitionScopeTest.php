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
use Middag\WordPress\Http\Contract\RequestAuthenticatorInterface;
use Middag\WordPress\Http\Response\RestResponse;
use Middag\WordPress\Http\WpRestKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_User;

/**
 * The REST kernel reads the meta-capability object id of a requirement from
 * the requirement's options, then from its definition's options, then from
 * the declaration's instanceId. It reads #[Auth] itself, without the
 * framework join, so no declaration scope is involved.
 *
 * @internal
 */
#[CoversClass(WpRestKernel::class)]
final class WpRestKernelDefinitionScopeTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_user_caps'] = [7 => ['manage_reports' => true, 'edit_post' => true]];
        $GLOBALS['__wp_test_user_can_calls'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_user_caps'], $GLOBALS['__wp_test_user_can_calls']);
    }

    /**
     * @param list<mixed> $expectedArgs
     */
    #[Test]
    #[DataProvider('objectIds')]
    public function theObjectIdComesFromTheHighestSourceThatSetsIt(string $action, string $capability, array $expectedArgs): void
    {
        self::assertTrue($this->kernel()->authorize(RestDefinitionScopeController::class, $action, $this->request()));

        self::assertSame(
            [['user' => 7, 'capability' => $capability, 'args' => $expectedArgs]],
            $GLOBALS['__wp_test_user_can_calls'],
        );
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: list<mixed>}>
     */
    public static function objectIds(): iterable
    {
        yield 'definition object option over the declaration' => ['definitionObject', 'manage_reports', [11]];

        yield 'definition class option over the declaration' => ['definitionClass', 'manage_reports', [11]];

        yield 'requirement option over the definition option' => ['requirementOverDefinition', 'manage_reports', [21]];

        yield 'declaration when no option sets it' => ['declarationOnly', 'edit_post', [4]];

        yield 'a zero option is a global check' => ['zeroOption', 'edit_post', []];
    }

    #[Test]
    public function anInvalidDefinitionObjectIdIsDeniedWithoutACheck(): void
    {
        $result = $this->kernel()->authorize(RestDefinitionScopeController::class, 'invalidDefinition', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('forbidden', $result->get_error_code());
        self::assertSame([], $GLOBALS['__wp_test_user_can_calls']);
    }

    private function kernel(): WpRestKernel
    {
        $authenticator = $this->createStub(RequestAuthenticatorInterface::class);
        $authenticator->method('resolveUser')->willReturn(new WP_User(7));

        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(false);

        return new WpRestKernel($container, $authenticator);
    }

    private function request(): WP_REST_Request
    {
        $request = new WP_REST_Request();
        $request->set_method('GET');

        return $request;
    }
}

/**
 * @internal
 */
final class RestDefinitionScopeController
{
    #[Auth(instanceId: 4, requirements: [new CapabilityRequirement(reference: new CapabilityReference('edit_post'), options: ['instanceid' => 0])])]
    public function zeroOption(): WP_REST_Response
    {
        return RestResponse::success([]);
    }

    #[Auth(instanceId: 4, requirements: [new RestScopedReportsDefinition()])]
    public function definitionObject(): WP_REST_Response
    {
        return RestResponse::success([]);
    }

    #[Auth(instanceId: 4, requirements: [RestScopedReportsDefinition::class])]
    public function definitionClass(): WP_REST_Response
    {
        return RestResponse::success([]);
    }

    #[Auth(instanceId: 4, requirements: [new CapabilityRequirement(reference: new CapabilityReference('manage_reports'), definition: new RestScopedReportsDefinition(), options: ['instanceid' => 21])])]
    public function requirementOverDefinition(): WP_REST_Response
    {
        return RestResponse::success([]);
    }

    #[Auth(capabilities: ['edit_post'], instanceId: 4)]
    public function declarationOnly(): WP_REST_Response
    {
        return RestResponse::success([]);
    }

    #[Auth(instanceId: 4, requirements: [new RestInvalidScopeDefinition()])]
    public function invalidDefinition(): WP_REST_Response
    {
        return RestResponse::success([]);
    }
}

/**
 * @internal
 */
final class RestScopedReportsDefinition implements CapabilityDefinitionInterface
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
final class RestInvalidScopeDefinition implements CapabilityDefinitionInterface
{
    public function capabilityReference(): CapabilityReference
    {
        return new CapabilityReference('manage_reports');
    }

    public function capabilityOptions(): array
    {
        return ['instanceid' => 'not-an-id'];
    }
}
