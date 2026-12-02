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

use LogicException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Middleware;
use Middag\Framework\Http\Auth\CapabilityReference;
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Contract\CapabilityDefinitionInterface;
use Middag\WordPress\Http\Contract\RequestAuthenticatorInterface;
use Middag\WordPress\Http\Contract\RestRouteMiddlewareInterface;
use Middag\WordPress\Http\Response\RestResponse;
use Middag\WordPress\Http\WpRestKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_User;

/**
 * @internal
 */
#[CoversClass(WpRestKernel::class)]
final class WpRestKernelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RestKernelMiddlewareRecorder::$calls = [];
        $GLOBALS['__wp_test_user_caps'] = [];
        $GLOBALS['__wp_test_user_can_calls'] = [];
        $GLOBALS['__wp_test_caps'] = [];
        $GLOBALS['__wp_test_cap_calls'] = [];
    }

    protected function tearDown(): void
    {
        unset(
            $GLOBALS['__wp_test_user_caps'],
            $GLOBALS['__wp_test_user_can_calls'],
            $GLOBALS['__wp_test_caps'],
            $GLOBALS['__wp_test_cap_calls'],
        );
        parent::tearDown();
    }

    #[Test]
    public function authorizeAllowsOptionsPreflightWithoutResolvingAUser(): void
    {
        $authenticator = $this->createMock(RequestAuthenticatorInterface::class);
        $authenticator->expects($this->never())->method('resolveUser');

        $kernel = new WpRestKernel($this->createStub(ContainerInterface::class), $authenticator);

        self::assertTrue($kernel->authorize(WpRestKernelTestController::class, 'authedAction', $this->request('OPTIONS')));
    }

    #[Test]
    public function authorizeAllowsAPublicRouteWithoutResolvingAUser(): void
    {
        $authenticator = $this->createMock(RequestAuthenticatorInterface::class);
        $authenticator->expects($this->never())->method('resolveUser');

        $kernel = new WpRestKernel($this->createStub(ContainerInterface::class), $authenticator);

        self::assertTrue($kernel->authorize(WpRestKernelTestController::class, 'publicAction', $this->request()));
    }

    #[Test]
    public function authorizeRejectsAnAnonymousRequestOnALoginRequiredRoute(): void
    {
        $authenticator = $this->createStub(RequestAuthenticatorInterface::class);
        $authenticator->method('resolveUser')->willReturn(null);

        $kernel = new WpRestKernel($this->createStub(ContainerInterface::class), $authenticator);
        $result = $kernel->authorize(WpRestKernelTestController::class, 'authedAction', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('unauthorized', $result->get_error_code());
    }

    #[Test]
    public function authorizeSurfacesAnAuthenticatorError(): void
    {
        $error = new WP_Error('token_expired', 'Token expired.', ['status' => 401]);
        $authenticator = $this->createStub(RequestAuthenticatorInterface::class);
        $authenticator->method('resolveUser')->willReturn($error);

        $kernel = new WpRestKernel($this->createStub(ContainerInterface::class), $authenticator);

        self::assertSame($error, $kernel->authorize(WpRestKernelTestController::class, 'authedAction', $this->request()));
    }

    #[Test]
    public function authorizeAllowsAnAuthenticatedUser(): void
    {
        $authenticator = $this->createStub(RequestAuthenticatorInterface::class);
        $authenticator->method('resolveUser')->willReturn(new WP_User(7));

        $kernel = new WpRestKernel($this->createStub(ContainerInterface::class), $authenticator);

        self::assertTrue($kernel->authorize(WpRestKernelTestController::class, 'authedAction', $this->request()));
    }

    #[Test]
    public function authorizeAllowsANonAdministratorWhoHoldsTheCapability(): void
    {
        $GLOBALS['__wp_test_user_caps'][7]['manage_options'] = true;

        $result = $this->kernelFor(new WP_User(7), isAdmin: false)
            ->authorize(WpRestKernelTestController::class, 'adminAction', $this->request());

        self::assertTrue($result);
    }

    #[Test]
    public function authorizeForbidsAnAdministratorWithoutTheCapability(): void
    {
        $result = $this->kernelFor(new WP_User(1), isAdmin: true)
            ->authorize(WpRestKernelTestController::class, 'adminAction', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('forbidden', $result->get_error_code());
        self::assertSame(403, $result->get_error_data()['status']);
    }

    #[Test]
    public function authorizeRequiresEveryListedCapability(): void
    {
        $GLOBALS['__wp_test_user_caps'][7]['edit_posts'] = true;

        $result = $this->kernelFor(new WP_User(7))
            ->authorize(WpRestKernelTestController::class, 'twoCapabilitiesAction', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('forbidden', $result->get_error_code());

        $GLOBALS['__wp_test_user_caps'][7]['publish_posts'] = true;

        self::assertTrue($this->kernelFor(new WP_User(7))
            ->authorize(WpRestKernelTestController::class, 'twoCapabilitiesAction', $this->request()));
    }

    #[Test]
    public function authorizePassesTheInstanceIdAsTheMetaCapabilityObjectId(): void
    {
        $GLOBALS['__wp_test_user_caps'][7]['edit_post'] = true;

        $result = $this->kernelFor(new WP_User(7))
            ->authorize(WpRestKernelTestController::class, 'metaCapabilityAction', $this->request());

        self::assertTrue($result);
        self::assertSame(
            [['user' => 7, 'capability' => 'edit_post', 'args' => [42]]],
            $GLOBALS['__wp_test_user_can_calls'],
        );
    }

    #[Test]
    public function authorizePrefersTheInstanceIdOfARequirementOverTheAttribute(): void
    {
        $GLOBALS['__wp_test_user_caps'][7]['edit_post'] = true;

        $this->kernelFor(new WP_User(7))
            ->authorize(WpRestKernelTestController::class, 'requirementObjectAction', $this->request());

        self::assertSame([99], $GLOBALS['__wp_test_user_can_calls'][0]['args']);
    }

    #[Test]
    public function authorizeChecksTheResolvedUserNotTheSessionUser(): void
    {
        // The session user holds the capability; the token user the
        // authenticator resolved does not. The resolved user decides.
        $GLOBALS['__wp_test_caps']['manage_options'] = true;
        $GLOBALS['__wp_test_user_caps'][1]['manage_options'] = true;

        $result = $this->kernelFor(new WP_User(7))
            ->authorize(WpRestKernelTestController::class, 'adminAction', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame(7, $GLOBALS['__wp_test_user_can_calls'][0]['user']);
        self::assertSame([], $GLOBALS['__wp_test_cap_calls'] ?? []);
    }

    #[Test]
    public function authorizeResolvesADefinitionRequirementToItsCapability(): void
    {
        $GLOBALS['__wp_test_user_caps'][7]['manage_reports'] = true;

        self::assertTrue($this->kernelFor(new WP_User(7))
            ->authorize(WpRestKernelTestController::class, 'definitionAction', $this->request()));
        self::assertTrue($this->kernelFor(new WP_User(7))
            ->authorize(WpRestKernelTestController::class, 'definitionClassAction', $this->request()));
    }

    #[Test]
    public function authorizeResolvesADefinitionClassFromTheContainer(): void
    {
        $GLOBALS['__wp_test_user_caps'][7]['approve_quotes'] = true;

        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturnCallback(static fn (string $id): bool => $id === WpRestKernelNeedyDefinition::class);
        $container->method('get')->willReturn(new WpRestKernelNeedyDefinition('approve_quotes'));

        self::assertTrue($this->kernelFor(new WP_User(7), container: $container)
            ->authorize(WpRestKernelTestController::class, 'needyDefinitionAction', $this->request()));
    }

    #[Test]
    public function authorizeDeniesARequirementItCannotResolve(): void
    {
        // The definition class needs a constructor argument and is not in the
        // container: the kernel cannot tell which capability it stands for, so
        // it denies instead of skipping the requirement.
        $result = $this->kernelFor(new WP_User(7))
            ->authorize(WpRestKernelTestController::class, 'needyDefinitionAction', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('forbidden', $result->get_error_code());
        self::assertSame([], $GLOBALS['__wp_test_user_can_calls'] ?? []);
    }

    #[Test]
    public function authorizeNeverConsultsIsAdminForCapabilities(): void
    {
        $GLOBALS['__wp_test_user_caps'][7]['manage_options'] = true;

        $authenticator = $this->createMock(RequestAuthenticatorInterface::class);
        $authenticator->method('resolveUser')->willReturn(new WP_User(7));
        $authenticator->expects($this->never())->method('isAdmin');

        $kernel = new WpRestKernel($this->createStub(ContainerInterface::class), $authenticator);

        self::assertTrue($kernel->authorize(WpRestKernelTestController::class, 'adminAction', $this->request()));
    }

    #[Test]
    public function handleReturnsTheControllerResponseUnchanged(): void
    {
        $kernel = new WpRestKernel($this->container(), $this->createStub(RequestAuthenticatorInterface::class));
        $response = $kernel->handle(WpRestKernelTestController::class, 'authedAction', $this->request());

        self::assertSame(200, $response->get_status());
        self::assertIsArray($response->get_data());
        self::assertTrue($response->get_data()['data']['authed']);
    }

    #[Test]
    public function handleEnvelopesANonResponseResult(): void
    {
        $kernel = new WpRestKernel($this->container(), $this->createStub(RequestAuthenticatorInterface::class));
        $response = $kernel->handle(WpRestKernelTestController::class, 'arrayAction', $this->request());

        self::assertSame(200, $response->get_status());
        self::assertTrue($response->get_data()['success']);
        self::assertSame(['plain' => true], $response->get_data()['data']);
    }

    #[Test]
    public function handleInjectsTheRequestArgument(): void
    {
        $kernel = new WpRestKernel($this->container(), $this->createStub(RequestAuthenticatorInterface::class));
        $response = $kernel->handle(WpRestKernelTestController::class, 'echoMethod', $this->request('DELETE'));

        self::assertSame('DELETE', $response->get_data()['data']['method']);
    }

    #[Test]
    public function handleReturnsAnInternalErrorWhenTheActionThrows(): void
    {
        $kernel = new WpRestKernel($this->container(), $this->createStub(RequestAuthenticatorInterface::class));
        $response = $kernel->handle(WpRestKernelTestController::class, 'boomAction', $this->request());

        self::assertSame(500, $response->get_status());
        self::assertFalse($response->get_data()['success']);
    }

    #[Test]
    public function handleRunsWithoutMiddlewareWhenNoneIsDeclared(): void
    {
        $kernel = new WpRestKernel($this->container(), $this->createStub(RequestAuthenticatorInterface::class));
        $kernel->handle(MiddlewarePipelineTestController::class, 'plainAction', $this->request());

        self::assertSame(['action'], RestKernelMiddlewareRecorder::$calls);
    }

    #[Test]
    public function handleLetsAMiddlewareShortCircuitBeforeTheAction(): void
    {
        $kernel = new WpRestKernel($this->container(), $this->createStub(RequestAuthenticatorInterface::class));
        $response = $kernel->handle(MiddlewarePipelineTestController::class, 'shortCircuited', $this->request());

        self::assertSame(403, $response->get_status());
        // The short-circuit ran; the action never did.
        self::assertSame(['short-circuit'], RestKernelMiddlewareRecorder::$calls);
    }

    #[Test]
    public function handleComposesClassMiddlewareOutsideMethodMiddleware(): void
    {
        $kernel = new WpRestKernel($this->container(), $this->createStub(RequestAuthenticatorInterface::class));
        $kernel->handle(ClassMiddlewareTestController::class, 'ordered', $this->request());

        self::assertSame(
            ['outer:before', 'inner:before', 'action', 'inner:after', 'outer:after'],
            RestKernelMiddlewareRecorder::$calls,
        );
    }

    #[Test]
    public function handleResolvesMiddlewareFromTheContainerWhenRegistered(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('has')->willReturnCallback(
            static fn (string $id): bool => $id === ConstructorRestMiddleware::class,
        );
        $container->method('get')->willReturnCallback(
            static fn (string $id): object => new ConstructorRestMiddleware('X'),
        );

        $kernel = new WpRestKernel($container, $this->createStub(RequestAuthenticatorInterface::class));
        $kernel->handle(MiddlewarePipelineTestController::class, 'containerResolved', $this->request());

        // Constructor-arg middleware cannot be `new`'d — proves the container path.
        self::assertSame(['ctor:X', 'action'], RestKernelMiddlewareRecorder::$calls);
    }

    #[Test]
    public function handleFailsLoudWhenAMiddlewareViolatesTheContract(): void
    {
        $kernel = new WpRestKernel($this->container(), $this->createStub(RequestAuthenticatorInterface::class));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/must implement/');

        $kernel->handle(MiddlewarePipelineTestController::class, 'misconfigured', $this->request());
    }

    #[Test]
    public function authorizeInheritsTheClassLevelAuthOfAParentController(): void
    {
        $result = $this->kernelFor(new WP_User(1), isAdmin: true)
            ->authorize(InheritingRestController::class, 'inheritedAction', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('forbidden', $result->get_error_code());
    }

    #[Test]
    public function authorizeIgnoresAnOptOutOnAnInheritedParentMethodUnderAProtectedParentClass(): void
    {
        $result = $this->kernelFor(new WP_User(0))
            ->authorize(InheritingRestController::class, 'openAction', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('unauthorized', $result->get_error_code());
    }

    #[Test]
    public function authorizeLetsTheNearestClassLevelAuthWin(): void
    {
        $result = $this->kernelFor(new WP_User(0))
            ->authorize(ReopenedRestController::class, 'inheritedAction', $this->request());

        self::assertTrue($result);
    }

    #[Test]
    public function handleInheritsTheClassLevelMiddlewareOfAParentController(): void
    {
        $kernel = new WpRestKernel($this->container(), $this->createStub(RequestAuthenticatorInterface::class));
        $response = $kernel->handle(InheritingMiddlewareController::class, 'reached', $this->request());

        self::assertSame(403, $response->get_status());
        self::assertSame(['short-circuit'], RestKernelMiddlewareRecorder::$calls);
    }

    #[Test]
    public function authorizeKeepsTheMethodLevelAuthOfAnOverriddenParentMethod(): void
    {
        $result = $this->kernelFor(new WP_User(1), isAdmin: true)
            ->authorize(OverridingRestController::class, 'guardedAction', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('forbidden', $result->get_error_code());
    }

    #[Test]
    public function authorizeReadsAClassLevelAuthDeclaredOnATrait(): void
    {
        $result = $this->kernelFor(new WP_User(1), isAdmin: true)
            ->authorize(TraitGuardedRestController::class, 'plainAction', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('forbidden', $result->get_error_code());
    }

    #[Test]
    public function authorizeRefusesAnAuthDeclaredOnAnInterface(): void
    {
        // The refusal is a LogicException; authorize() fails closed on any
        // error while resolving the requirements, logs it and answers 403.
        $result = $this->kernelFor(new WP_User(1), isAdmin: true)
            ->authorize(InterfaceGuardedRestController::class, 'plainAction', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('forbidden', $result->get_error_code());
    }

    #[Test]
    public function authorizeIgnoresAnAncestorClassLevelOptOut(): void
    {
        $result = $this->kernelFor(new WP_User(0))
            ->authorize(ChildOfOpenRestBaseController::class, 'act', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('unauthorized', $result->get_error_code());
    }

    #[Test]
    public function authorizeIgnoresAnOptOutOnAnOverriddenParentMethod(): void
    {
        $result = $this->kernelFor(new WP_User(0))
            ->authorize(OverridingOpenMethodRestController::class, 'act', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('unauthorized', $result->get_error_code());
    }

    #[Test]
    public function authorizeIgnoresAnOptOutOnAnInheritedMethod(): void
    {
        // The child does not override: the opt-out is not in the concrete class body.
        $result = $this->kernelFor(new WP_User(0))
            ->authorize(InheritingOpenMethodRestController::class, 'act', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('unauthorized', $result->get_error_code());
    }

    #[Test]
    public function authorizeUnionsTheCapabilitiesOfParentAndChildClasses(): void
    {
        $GLOBALS['__wp_test_user_caps'][7]['cap_child'] = true;

        $result = $this->kernelFor(new WP_User(7))
            ->authorize(UnionChildRestController::class, 'act', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('forbidden', $result->get_error_code());

        $GLOBALS['__wp_test_user_caps'][7]['cap_parent'] = true;

        self::assertTrue($this->kernelFor(new WP_User(7))
            ->authorize(UnionChildRestController::class, 'act', $this->request()));
    }

    #[Test]
    public function authorizeReadsAnAuthDeclaredOnANestedTrait(): void
    {
        $result = $this->kernelFor(new WP_User(7))
            ->authorize(NestedTraitRestController::class, 'plainAction', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('forbidden', $result->get_error_code());
    }

    #[Test]
    public function authorizeKeepsTheAuthOfATraitMethodTheClassOverrides(): void
    {
        $result = $this->kernelFor(new WP_User(7))
            ->authorize(TraitMethodOverrideRestController::class, 'act', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('forbidden', $result->get_error_code());
    }

    #[Test]
    public function authorizeIgnoresAParentMethodOptOutUnderAProtectedChildClass(): void
    {
        $anonymous = $this->kernelFor(new WP_User(0))
            ->authorize(ProtectedChildOfOpenMethodController::class, 'act', $this->request());

        self::assertInstanceOf(WP_Error::class, $anonymous);
        self::assertSame('unauthorized', $anonymous->get_error_code());

        $user = $this->kernelFor(new WP_User(7))
            ->authorize(ProtectedChildOfOpenMethodController::class, 'act', $this->request());

        self::assertInstanceOf(WP_Error::class, $user);
        self::assertSame('forbidden', $user->get_error_code());

        $GLOBALS['__wp_test_user_caps'][7]['cap_child'] = true;

        self::assertTrue($this->kernelFor(new WP_User(7))
            ->authorize(ProtectedChildOfOpenMethodController::class, 'act', $this->request()));
    }

    #[Test]
    public function handleRunsAMiddlewareOnceEvenWhenItsDeclarationsDiffer(): void
    {
        $kernel = new WpRestKernel($this->container(), $this->createStub(RequestAuthenticatorInterface::class));
        $kernel->handle(DifferingMiddlewareController::class, 'act', $this->request());

        // First occurrence wins (outermost); the later declaration of the same id is dropped.
        self::assertSame(
            ['outer:before', 'inner:before', 'action', 'inner:after', 'outer:after'],
            RestKernelMiddlewareRecorder::$calls,
        );
    }

    #[Test]
    public function authorizeLetsAProtectiveInheritedMethodBeatAConcreteClassOptOut(): void
    {
        $result = $this->kernelFor(new WP_User(0))
            ->authorize(OpenClassOverProtectedParentMethodController::class, 'act', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('unauthorized', $result->get_error_code());
    }

    #[Test]
    public function authorizeLetsAProtectiveTraitMethodBeatAConcreteClassOptOut(): void
    {
        $result = $this->kernelFor(new WP_User(0))
            ->authorize(OpenClassOverProtectedTraitMethodController::class, 'act', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('unauthorized', $result->get_error_code());
    }

    #[Test]
    public function authorizeLetsAProtectiveOverriddenPrototypeBeatAConcreteClassOptOut(): void
    {
        $result = $this->kernelFor(new WP_User(0))
            ->authorize(OpenClassOverridingProtectedPrototypeController::class, 'act', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('unauthorized', $result->get_error_code());
    }

    #[Test]
    public function authorizeMatchesATraitAliasCaseInsensitively(): void
    {
        $result = $this->kernelFor(new WP_User(7))
            ->authorize(AliasedTraitRestController::class, 'renamed', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('forbidden', $result->get_error_code());
    }

    #[Test]
    public function authorizeIgnoresAnOptOutOnATraitMethodOfTheConcreteClass(): void
    {
        $result = $this->kernelFor(new WP_User(0))
            ->authorize(OpenTraitMethodRestController::class, 'act', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('unauthorized', $result->get_error_code());
    }

    #[Test]
    public function authorizeChecksEachDeclarationWithItsOwnInstanceId(): void
    {
        $GLOBALS['__wp_test_user_caps'][7]['cap_a'] = true;
        $GLOBALS['__wp_test_user_caps'][7]['cap_b'] = true;

        $result = $this->kernelFor(new WP_User(7))
            ->authorize(InstanceChildRestController::class, 'act', $this->request());

        self::assertTrue($result);

        $calls = array_map(
            static fn (array $call): string => $call['capability'] . ':' . implode(',', $call['args']),
            $GLOBALS['__wp_test_user_can_calls'],
        );
        sort($calls);

        self::assertSame(['cap_a:5', 'cap_b:9'], $calls);
    }

    #[Test]
    public function handleDoesNotRunTheSameMiddlewareTwice(): void
    {
        $kernel = new WpRestKernel($this->container(), $this->createStub(RequestAuthenticatorInterface::class));
        $kernel->handle(DuplicateMiddlewareController::class, 'act', $this->request());

        self::assertSame(['outer:before', 'action', 'outer:after'], RestKernelMiddlewareRecorder::$calls);
    }

    #[Test]
    public function authorizeHonoursAnOptOutOnTheConcreteClass(): void
    {
        self::assertTrue($this->kernelFor(new WP_User(0))
            ->authorize(OpenConcreteRestController::class, 'act', $this->request()));
    }

    #[Test]
    public function authorizeIgnoresAnOptOutDeclaredOnATrait(): void
    {
        $result = $this->kernelFor(new WP_User(0))
            ->authorize(OpenTraitRestController::class, 'act', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('unauthorized', $result->get_error_code());
    }

    #[Test]
    public function authorizeHonoursAnOptOutOnAMethodTheConcreteRewritesOverATraitMethod(): void
    {
        self::assertTrue($this->kernelFor(new WP_User(0))
            ->authorize(RewritingTraitOptOutRestController::class, 'act', $this->request()));
    }

    #[Test]
    public function authorizeIgnoresAnOptOutCarriedByATraitAlias(): void
    {
        $result = $this->kernelFor(new WP_User(0))
            ->authorize(AliasedTraitOptOutRestController::class, 'open', $this->request());

        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('unauthorized', $result->get_error_code());
    }

    #[Test]
    public function handleRunsAParentMiddlewareOnceWhenTheChildRepeatsIt(): void
    {
        $kernel = new WpRestKernel($this->container(), $this->createStub(RequestAuthenticatorInterface::class));
        $kernel->handle(RepeatingMiddlewareController::class, 'act', $this->request());

        self::assertSame(
            ['outer:before', 'inner:before', 'action', 'inner:after', 'outer:after'],
            RestKernelMiddlewareRecorder::$calls,
        );
    }

    #[Test]
    public function handleRunsTheBaseClassMiddlewareAlongsideTheSubclassOne(): void
    {
        $kernel = new WpRestKernel($this->container(), $this->createStub(RequestAuthenticatorInterface::class));
        $kernel->handle(AccumulatingMiddlewareController::class, 'act', $this->request());

        self::assertSame(
            ['outer:before', 'inner:before', 'method:before', 'action', 'method:after', 'inner:after', 'outer:after'],
            RestKernelMiddlewareRecorder::$calls,
        );
    }

    #[Test]
    public function handleRunsTraitMiddleware(): void
    {
        $kernel = new WpRestKernel($this->container(), $this->createStub(RequestAuthenticatorInterface::class));
        $kernel->handle(TraitMiddlewareController::class, 'act', $this->request());

        self::assertSame(['outer:before', 'action', 'outer:after'], RestKernelMiddlewareRecorder::$calls);
    }

    #[Test]
    public function handleRunsTheMiddlewareOfAnOverriddenParentMethod(): void
    {
        $kernel = new WpRestKernel($this->container(), $this->createStub(RequestAuthenticatorInterface::class));
        $kernel->handle(OverridingMiddlewareMethodController::class, 'act', $this->request());

        self::assertSame(['outer:before', 'action', 'outer:after'], RestKernelMiddlewareRecorder::$calls);
    }

    #[Test]
    public function handleRefusesMiddlewareDeclaredOnAnInterface(): void
    {
        $kernel = new WpRestKernel($this->container(), $this->createStub(RequestAuthenticatorInterface::class));

        try {
            $kernel->handle(InterfaceMiddlewareController::class, 'act', $this->request());
            self::fail('handle() must refuse #[Middleware] on an interface.');
        } catch (LogicException) {
            self::assertSame([], RestKernelMiddlewareRecorder::$calls);
        }
    }

    private function kernelFor(WP_User $user, bool $isAdmin = false, ?ContainerInterface $container = null): WpRestKernel
    {
        $authenticator = $this->createStub(RequestAuthenticatorInterface::class);
        $authenticator->method('resolveUser')->willReturn($user);
        $authenticator->method('isAdmin')->willReturn($isAdmin);

        return new WpRestKernel($container ?? $this->createStub(ContainerInterface::class), $authenticator);
    }

    private function request(string $method = 'GET'): WP_REST_Request
    {
        $request = new WP_REST_Request();
        $request->set_method($method);

        return $request;
    }

    private function container(): ContainerInterface
    {
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(false);

        return $container;
    }
}

/**
 * Controller double exercising the kernel's auth modes + return-value handling.
 *
 * @internal
 */
final class WpRestKernelTestController
{
    #[Auth(login: false)]
    public function publicAction(): WP_REST_Response
    {
        return RestResponse::success(['public' => true]);
    }

    public function authedAction(): WP_REST_Response
    {
        return RestResponse::success(['authed' => true]);
    }

    #[Auth(capabilities: ['manage_options'])]
    public function adminAction(): WP_REST_Response
    {
        return RestResponse::success(['admin' => true]);
    }

    #[Auth(capabilities: ['edit_posts', 'publish_posts'])]
    public function twoCapabilitiesAction(): WP_REST_Response
    {
        return RestResponse::success(['both' => true]);
    }

    #[Auth(capabilities: ['edit_post'], instanceId: 42)]
    public function metaCapabilityAction(): WP_REST_Response
    {
        return RestResponse::success(['meta' => true]);
    }

    #[Auth(instanceId: 42, requirements: [new CapabilityRequirement(new CapabilityReference('edit_post'), options: ['instanceid' => 99])])]
    public function requirementObjectAction(): WP_REST_Response
    {
        return RestResponse::success(['requirement' => true]);
    }

    #[Auth(requirements: [new WpRestKernelReportsDefinition()])]
    public function definitionAction(): WP_REST_Response
    {
        return RestResponse::success(['definition' => true]);
    }

    #[Auth(requirements: [WpRestKernelReportsDefinition::class])]
    public function definitionClassAction(): WP_REST_Response
    {
        return RestResponse::success(['definition-class' => true]);
    }

    #[Auth(requirements: [WpRestKernelNeedyDefinition::class])]
    public function needyDefinitionAction(): WP_REST_Response
    {
        return RestResponse::success(['needy' => true]);
    }

    /**
     * @return array<string, bool>
     */
    public function arrayAction(): array
    {
        return ['plain' => true];
    }

    public function echoMethod(WP_REST_Request $request): WP_REST_Response
    {
        return RestResponse::success(['method' => $request->get_method()]);
    }

    public function boomAction(): WP_REST_Response
    {
        throw new RuntimeException('boom');
    }
}

/**
 * Ordered record of what ran during a dispatch, so the middleware pipeline tests
 * can assert both that a link ran and where in the chain it sat.
 *
 * @internal
 */
final class RestKernelMiddlewareRecorder
{
    /** @var list<string> */
    public static array $calls = [];
}

/**
 * Denies before the action, recording that it ran (the action must not).
 *
 * @internal
 */
final class ShortCircuitRestMiddleware implements RestRouteMiddlewareInterface
{
    public function process(WP_REST_Request $request, callable $next): WP_REST_Response
    {
        RestKernelMiddlewareRecorder::$calls[] = 'short-circuit';

        return RestResponse::forbidden('Denied.');
    }
}

/**
 * Wraps the chain, recording before/after so ordering is observable.
 *
 * @internal
 */
final class OuterRestMiddleware implements RestRouteMiddlewareInterface
{
    public function process(WP_REST_Request $request, callable $next): WP_REST_Response
    {
        RestKernelMiddlewareRecorder::$calls[] = 'outer:before';
        $response = $next($request);
        RestKernelMiddlewareRecorder::$calls[] = 'outer:after';

        return $response;
    }
}

/**
 * @internal
 */
final class InnerRestMiddleware implements RestRouteMiddlewareInterface
{
    public function process(WP_REST_Request $request, callable $next): WP_REST_Response
    {
        RestKernelMiddlewareRecorder::$calls[] = 'inner:before';
        $response = $next($request);
        RestKernelMiddlewareRecorder::$calls[] = 'inner:after';

        return $response;
    }
}

/**
 * Requires a constructor argument, so a zero-argument `new` cannot build it —
 * only the container can, which is exactly what the resolution test asserts.
 *
 * @internal
 */
final readonly class ConstructorRestMiddleware implements RestRouteMiddlewareInterface
{
    public function __construct(private string $tag) {}

    public function process(WP_REST_Request $request, callable $next): WP_REST_Response
    {
        RestKernelMiddlewareRecorder::$calls[] = 'ctor:' . $this->tag;

        return $next($request);
    }
}

/**
 * Does NOT implement {@see RestRouteMiddlewareInterface} — the fail-loud case.
 *
 * @internal
 */
final class NotARestMiddleware {}

/**
 * Controller double exercising the `#[Middleware]` pipeline.
 *
 * @internal
 */
final class MiddlewarePipelineTestController
{
    public function plainAction(): WP_REST_Response
    {
        RestKernelMiddlewareRecorder::$calls[] = 'action';

        return RestResponse::success(['plain' => true]);
    }

    #[Middleware(ShortCircuitRestMiddleware::class)]
    public function shortCircuited(): WP_REST_Response
    {
        RestKernelMiddlewareRecorder::$calls[] = 'action';

        return RestResponse::success(['reached' => true]);
    }

    #[Middleware(ConstructorRestMiddleware::class)]
    public function containerResolved(): WP_REST_Response
    {
        RestKernelMiddlewareRecorder::$calls[] = 'action';

        return RestResponse::success();
    }

    #[Middleware(NotARestMiddleware::class)]
    public function misconfigured(): WP_REST_Response
    {
        return RestResponse::success();
    }
}

/**
 * Class-level middleware wraps method-level middleware: proves both attribute
 * levels run and that the class level sits outermost.
 *
 * @internal
 */
#[Middleware(OuterRestMiddleware::class)]
final class ClassMiddlewareTestController
{
    #[Middleware(InnerRestMiddleware::class)]
    public function ordered(): WP_REST_Response
    {
        RestKernelMiddlewareRecorder::$calls[] = 'action';

        return RestResponse::success();
    }
}

/**
 * Capability definition the kernel can build with a zero-argument `new`.
 *
 * @internal
 */
final class WpRestKernelReportsDefinition implements CapabilityDefinitionInterface
{
    public function capabilityReference(): CapabilityReference
    {
        return new CapabilityReference('manage_reports');
    }

    public function capabilityOptions(): array
    {
        return [];
    }
}

/**
 * Capability definition with a required constructor argument: only the
 * container can build it.
 *
 * @internal
 */
final readonly class WpRestKernelNeedyDefinition implements CapabilityDefinitionInterface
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

/**
 * Guarded base controller: the class-level #[Auth] must reach subclasses.
 *
 * @internal
 */
#[Auth(capabilities: ['manage_options'])]
abstract class GuardedRestBaseController
{
    public function inheritedAction(): WP_REST_Response
    {
        return RestResponse::success(['inherited' => true]);
    }

    #[Auth(login: false)]
    public function openAction(): WP_REST_Response
    {
        return RestResponse::success(['open' => true]);
    }
}

/**
 * @internal
 */
final class InheritingRestController extends GuardedRestBaseController {}

/**
 * A subclass that declares its own class-level #[Auth]: the nearest wins.
 *
 * @internal
 */
#[Auth(login: false)]
final class ReopenedRestController extends GuardedRestBaseController {}

/**
 * @internal
 */
#[Middleware(ShortCircuitRestMiddleware::class)]
abstract class MiddlewareGuardedRestBaseController
{
    public function reached(): WP_REST_Response
    {
        RestKernelMiddlewareRecorder::$calls[] = 'action';

        return RestResponse::success(['reached' => true]);
    }
}

/**
 * @internal
 */
final class InheritingMiddlewareController extends MiddlewareGuardedRestBaseController {}

/**
 * @internal
 */
abstract class MethodGuardedRestBaseController
{
    #[Auth(capabilities: ['manage_options'])]
    public function guardedAction(): WP_REST_Response
    {
        return RestResponse::success(['base' => true]);
    }
}

/**
 * Overrides the guarded method without an attribute: the ancestor's
 * method-level #[Auth] must still apply.
 *
 * @internal
 */
final class OverridingRestController extends MethodGuardedRestBaseController
{
    public function guardedAction(): WP_REST_Response
    {
        return RestResponse::success(['child' => true]);
    }
}

/**
 * @internal
 */
#[Auth(capabilities: ['manage_options'])]
trait GuardedRestTrait {}

/**
 * @internal
 */
final class TraitGuardedRestController
{
    use GuardedRestTrait;

    public function plainAction(): WP_REST_Response
    {
        return RestResponse::success();
    }
}

/**
 * @internal
 */
#[Auth(capabilities: ['manage_options'])]
interface GuardedRestContract {}

/**
 * @internal
 */
final class InterfaceGuardedRestController implements GuardedRestContract
{
    public function plainAction(): WP_REST_Response
    {
        return RestResponse::success();
    }
}

/**
 * @internal
 */
final class MethodRestMiddleware implements RestRouteMiddlewareInterface
{
    public function process(WP_REST_Request $request, callable $next): WP_REST_Response
    {
        RestKernelMiddlewareRecorder::$calls[] = 'method:before';
        $response = $next($request);
        RestKernelMiddlewareRecorder::$calls[] = 'method:after';

        return $response;
    }
}

/**
 * @internal
 */
#[Auth(login: false)]
abstract class OpenRestBaseController
{
    public function act(): WP_REST_Response
    {
        return RestResponse::success();
    }
}

/**
 * @internal
 */
final class ChildOfOpenRestBaseController extends OpenRestBaseController {}

/**
 * @internal
 */
abstract class OpenMethodRestBaseController
{
    #[Auth(login: false)]
    public function act(): WP_REST_Response
    {
        return RestResponse::success();
    }
}

/**
 * @internal
 */
final class OverridingOpenMethodRestController extends OpenMethodRestBaseController
{
    public function act(): WP_REST_Response
    {
        return RestResponse::success();
    }
}

/**
 * @internal
 */
final class InheritingOpenMethodRestController extends OpenMethodRestBaseController {}

/**
 * @internal
 */
#[Auth(login: false)]
final class OpenConcreteRestController
{
    public function act(): WP_REST_Response
    {
        return RestResponse::success();
    }
}

/**
 * @internal
 */
#[Auth(login: false)]
trait OpenRestTrait {}

/**
 * @internal
 */
final class OpenTraitRestController
{
    use OpenRestTrait;

    public function act(): WP_REST_Response
    {
        return RestResponse::success();
    }
}

/**
 * @internal
 */
#[Middleware(OuterRestMiddleware::class)]
abstract class AccumulatingMiddlewareBaseController {}

/**
 * @internal
 */
#[Middleware(InnerRestMiddleware::class)]
final class AccumulatingMiddlewareController extends AccumulatingMiddlewareBaseController
{
    #[Middleware(MethodRestMiddleware::class)]
    public function act(): WP_REST_Response
    {
        RestKernelMiddlewareRecorder::$calls[] = 'action';

        return RestResponse::success();
    }
}

/**
 * @internal
 */
#[Middleware(OuterRestMiddleware::class)]
trait MiddlewareRestTrait {}

/**
 * @internal
 */
final class TraitMiddlewareController
{
    use MiddlewareRestTrait;

    public function act(): WP_REST_Response
    {
        RestKernelMiddlewareRecorder::$calls[] = 'action';

        return RestResponse::success();
    }
}

/**
 * @internal
 */
abstract class MiddlewareMethodBaseController
{
    #[Middleware(OuterRestMiddleware::class)]
    public function act(): WP_REST_Response
    {
        RestKernelMiddlewareRecorder::$calls[] = 'action';

        return RestResponse::success();
    }
}

/**
 * @internal
 */
final class OverridingMiddlewareMethodController extends MiddlewareMethodBaseController
{
    public function act(): WP_REST_Response
    {
        RestKernelMiddlewareRecorder::$calls[] = 'action';

        return RestResponse::success();
    }
}

/**
 * @internal
 */
#[Middleware(ShortCircuitRestMiddleware::class)]
interface MiddlewareRestContract {}

/**
 * @internal
 */
final class InterfaceMiddlewareController implements MiddlewareRestContract
{
    public function act(): WP_REST_Response
    {
        RestKernelMiddlewareRecorder::$calls[] = 'action';

        return RestResponse::success();
    }
}

/**
 * @internal
 */
#[Auth(capabilities: ['cap_parent'])]
abstract class UnionParentRestController
{
    public function act(): WP_REST_Response
    {
        return RestResponse::success();
    }
}

/**
 * @internal
 */
#[Auth(capabilities: ['cap_child'])]
final class UnionChildRestController extends UnionParentRestController {}

/**
 * @internal
 */
#[Auth(capabilities: ['manage_options'])]
trait InnerAuthRestTrait {}

/**
 * @internal
 */
trait OuterAuthRestTrait
{
    use InnerAuthRestTrait;
}

/**
 * @internal
 */
final class NestedTraitRestController
{
    use OuterAuthRestTrait;

    public function plainAction(): WP_REST_Response
    {
        return RestResponse::success();
    }
}

/**
 * @internal
 */
trait GuardedMethodRestTrait
{
    #[Auth(capabilities: ['manage_options'])]
    public function act(): WP_REST_Response
    {
        return RestResponse::success(['trait' => true]);
    }
}

/**
 * @internal
 */
final class TraitMethodOverrideRestController
{
    use GuardedMethodRestTrait;

    public function act(): WP_REST_Response
    {
        return RestResponse::success(['class' => true]);
    }
}

/**
 * @internal
 */
#[Auth(capabilities: ['cap_child'])]
final class ProtectedChildOfOpenMethodController extends OpenMethodRestBaseController {}

/**
 * @internal
 */
#[Middleware(OuterRestMiddleware::class)]
abstract class DuplicateMiddlewareBaseController {}

/**
 * @internal
 */
#[Middleware(OuterRestMiddleware::class)]
final class DuplicateMiddlewareController extends DuplicateMiddlewareBaseController
{
    #[Middleware(OuterRestMiddleware::class)]
    public function act(): WP_REST_Response
    {
        RestKernelMiddlewareRecorder::$calls[] = 'action';

        return RestResponse::success();
    }
}

/**
 * @internal
 */
#[Middleware(OuterRestMiddleware::class, InnerRestMiddleware::class)]
final class DifferingMiddlewareController
{
    #[Middleware(OuterRestMiddleware::class)]
    public function act(): WP_REST_Response
    {
        RestKernelMiddlewareRecorder::$calls[] = 'action';

        return RestResponse::success();
    }
}

/**
 * @internal
 */
abstract class ProtectedMethodParentController
{
    #[Auth(capabilities: ['manage_options'])]
    public function act(): WP_REST_Response
    {
        return RestResponse::success();
    }
}

/**
 * @internal
 */
#[Auth(login: false)]
final class OpenClassOverProtectedParentMethodController extends ProtectedMethodParentController {}

/**
 * @internal
 */
#[Auth(login: false)]
final class OpenClassOverridingProtectedPrototypeController extends ProtectedMethodParentController
{
    public function act(): WP_REST_Response
    {
        return RestResponse::success();
    }
}

/**
 * @internal
 */
#[Auth(login: false)]
final class OpenClassOverProtectedTraitMethodController
{
    use GuardedMethodRestTrait;
}

/**
 * @internal
 */
trait AliasedGuardedRestTrait
{
    #[Auth(capabilities: ['manage_options'])]
    public function act(): WP_REST_Response
    {
        return RestResponse::success();
    }
}

/**
 * @internal
 */
final class AliasedTraitRestController
{
    use AliasedGuardedRestTrait {
        act as Renamed;
    }

    public function renamed(): WP_REST_Response
    {
        return RestResponse::success();
    }
}

/**
 * @internal
 */
trait OpenMethodRestTrait
{
    #[Auth(login: false)]
    public function act(): WP_REST_Response
    {
        return RestResponse::success();
    }
}

/**
 * @internal
 */
final class OpenTraitMethodRestController
{
    use OpenMethodRestTrait;
}

/**
 * @internal
 */
#[Auth(capabilities: ['cap_a'], instanceId: 5)]
abstract class InstanceParentRestController
{
    public function act(): WP_REST_Response
    {
        return RestResponse::success();
    }
}

/**
 * @internal
 */
#[Auth(capabilities: ['cap_b'], instanceId: 9)]
final class InstanceChildRestController extends InstanceParentRestController {}

/**
 * @internal
 */
trait OptOutMethodRestTrait
{
    #[Auth(login: false)]
    public function act(): WP_REST_Response
    {
        return RestResponse::success();
    }
}

/**
 * @internal
 */
#[Auth]
final class RewritingTraitOptOutRestController
{
    use OptOutMethodRestTrait;

    #[Auth(login: false)]
    public function act(): WP_REST_Response
    {
        return RestResponse::success();
    }
}

/**
 * @internal
 */
#[Auth]
final class AliasedTraitOptOutRestController
{
    use OptOutMethodRestTrait {
        act as open;
    }
}

/**
 * @internal
 */
#[Middleware(OuterRestMiddleware::class)]
abstract class RepeatingMiddlewareBaseController {}

/**
 * @internal
 */
#[Middleware(OuterRestMiddleware::class, InnerRestMiddleware::class)]
final class RepeatingMiddlewareController extends RepeatingMiddlewareBaseController
{
    public function act(): WP_REST_Response
    {
        RestKernelMiddlewareRecorder::$calls[] = 'action';

        return RestResponse::success();
    }
}
