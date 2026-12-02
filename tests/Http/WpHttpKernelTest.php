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
use Middag\Framework\Exception\MiddagAuthorizationException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Contract\ControllerInterface;
use Middag\WordPress\Http\Controller\AbstractWpController;
use Middag\WordPress\Http\WpHttpKernel;
use Middag\WordPress\Security\Attribute\Nonce;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionMethod;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

/**
 * @internal
 */
#[CoversClass(WpHttpKernel::class)]
#[CoversClass(Nonce::class)]
final class WpHttpKernelTest extends TestCase
{
    protected function setUp(): void
    {
        $_REQUEST = [];
        unset($_SERVER['HTTP_X_WP_NONCE'], $GLOBALS['__wp_test_logged_in'], $GLOBALS['__wp_test_auth_redirected']);
    }

    protected function tearDown(): void
    {
        $_REQUEST = [];
        unset($_SERVER['HTTP_X_WP_NONCE'], $GLOBALS['__wp_test_logged_in'], $GLOBALS['__wp_test_auth_redirected']);
    }

    /**
     * Only {@see AbstractWpController} enforces #[Auth] (its setRequireLogin()
     * and setRequireCapabilities() call WordPress). A controller that
     * implements the contract itself would receive the flags and run without
     * the checks, so a declaration anywhere on its path is refused.
     *
     * @param class-string<ControllerInterface> $controllerClass
     */
    #[Test]
    #[DataProvider('controllersOutsideTheBaseDeclaringAuth')]
    public function aControllerOutsideTheBaseThatDeclaresAuthIsRefused(string $controllerClass): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(sprintf(
            '%s::%s declares #[Auth], but only controllers that extend %s enforce it; extend the adapter base controller.',
            $controllerClass,
            'act',
            AbstractWpController::class,
        ));

        $this->applyRouteAuth(new $controllerClass(), 'act');
    }

    /**
     * @return iterable<string, array{0: class-string<ControllerInterface>}>
     */
    public static function controllersOutsideTheBaseDeclaringAuth(): iterable
    {
        yield 'on the class' => [FixtureOwnAuthOnClassController::class];

        yield 'on the method' => [FixtureOwnAuthOnMethodController::class];

        yield 'on an ancestor' => [FixtureOwnAuthOnAncestorController::class];

        yield 'on a trait' => [FixtureOwnAuthOnTraitController::class];

        yield 'on a trait method' => [FixtureOwnAuthOnTraitMethodController::class];

        yield 'on a trait method aliased to the action' => [FixtureOwnAuthOnAliasedTraitMethodController::class];

        yield 'on a trait method aliased to the action the class declares itself' => [FixtureOwnAuthOnAliasedTraitMethodRewrittenController::class];

        yield 'on a trait method aliased in a nested trait that declares the action' => [FixtureOwnAuthOnNestedAliasController::class];
    }

    #[Test]
    public function aControllerOfTheBaseThatDeclaresAuthIsAuthorized(): void
    {
        $GLOBALS['__wp_test_logged_in'] = false;

        $this->applyRouteAuth(new FixtureBaseAuthController(), 'act');

        self::assertTrue($GLOBALS['__wp_test_auth_redirected'] ?? false, 'The base controller must apply the login gate of #[Auth].');
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function aControllerOutsideTheBaseWithoutAuthPasses(): void
    {
        $this->applyRouteAuth(new FixtureNonceController(), 'open');
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function aValidNoncePassesTheGate(): void
    {
        $_REQUEST['_wpnonce'] = 'nonce-do-thing';

        $this->applyPlatformAuth(new FixtureNonceController(), 'guarded');
    }

    #[Test]
    public function aMissingNonceIsRejected(): void
    {
        $this->expectException(MiddagAuthorizationException::class);

        $this->applyPlatformAuth(new FixtureNonceController(), 'guarded');
    }

    #[Test]
    public function anInvalidNonceIsRejected(): void
    {
        $_REQUEST['_wpnonce'] = 'forged';

        $this->expectException(MiddagAuthorizationException::class);

        $this->applyPlatformAuth(new FixtureNonceController(), 'guarded');
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function theHeaderFallbackIsAccepted(): void
    {
        $_SERVER['HTTP_X_WP_NONCE'] = 'nonce-do-thing';

        $this->applyPlatformAuth(new FixtureNonceController(), 'guarded');
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function aCustomParamNameIsResolved(): void
    {
        $_REQUEST['custom_nonce'] = 'nonce-custom-action';

        $this->applyPlatformAuth(new FixtureNonceController(), 'customParam');
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function anUnguardedActionIsANoOp(): void
    {
        $this->applyPlatformAuth(new FixtureNonceController(), 'open');
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function aNonRequiredNonceIsANoOp(): void
    {
        $this->applyPlatformAuth(new FixtureNonceController(), 'optional');
    }

    #[Test]
    public function theClassLevelAttributeGuardsEveryAction(): void
    {
        $this->expectException(MiddagAuthorizationException::class);

        $this->applyPlatformAuth(new FixtureClassNonceController(), 'anything');
    }

    #[Test]
    public function anInheritedNonceOptOutDoesNotLiftTheClassNonce(): void
    {
        $this->expectException(MiddagAuthorizationException::class);

        $this->applyPlatformAuth(new FixtureClassNonceController(), 'optional');
    }

    #[Test]
    public function aTraitNonceOptOutDoesNotLiftTheClassNonce(): void
    {
        $this->expectException(MiddagAuthorizationException::class);

        $this->applyPlatformAuth(new FixtureTraitOptOutNonceController(), 'optional');
    }

    #[Test]
    public function aNonceOptOutCarriedByATraitAliasDoesNotLiftTheClassNonce(): void
    {
        $this->expectException(MiddagAuthorizationException::class);

        $this->applyPlatformAuth(new FixtureAliasedOptOutNonceController(), 'skip');
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function aNonceOptOutOnAMethodTheConcreteRewritesOverATraitMethodCounts(): void
    {
        $this->applyPlatformAuth(new FixtureRewritingOptOutNonceController(), 'optional');
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function aNonceOptOutDeclaredOnTheConcreteMethodCounts(): void
    {
        $this->applyPlatformAuth(new FixtureOwnOptOutNonceController(), 'optional');
    }

    #[Test]
    public function anInheritedMethodNonceGuardsAnOverrideThatDeclaresNone(): void
    {
        $this->expectException(MiddagAuthorizationException::class);

        $this->applyPlatformAuth(new FixtureOverridingNonceChildController(), 'save');
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function theNearestInheritedMethodNonceIsTheOneChecked(): void
    {
        $_REQUEST['_wpnonce'] = 'nonce-method';

        $this->applyPlatformAuth(new FixtureOverridingNonceChildController(), 'save');
    }

    #[Test]
    public function anInheritedClassNonceGuardsAChildWithoutOne(): void
    {
        $this->expectException(MiddagAuthorizationException::class);

        $this->applyPlatformAuth(new FixtureInheritingNonceChildController(), 'other');
    }

    #[Test]
    public function aTraitClassNonceGuardsTheClassThatUsesIt(): void
    {
        $this->expectException(MiddagAuthorizationException::class);

        $this->applyPlatformAuth(new FixtureTraitClassNonceController(), 'other');
    }

    #[Test]
    #[DoesNotPerformAssertions]
    public function anOptOutOnTheConcreteClassStillLiftsAnInheritedClassNonce(): void
    {
        $this->applyPlatformAuth(new FixtureOptOutChildOfNonceController(), 'other');
    }

    #[Test]
    public function aNonceOnAnInterfaceMethodIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('#[Nonce] on interface');

        $this->applyPlatformAuth(new FixtureInterfaceMethodNonceController(), 'store');
    }

    #[Test]
    public function aNonceOnAnInterfaceIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('#[Nonce] on interface');

        $this->applyPlatformAuth(new FixtureInterfaceNonceController(), 'store');
    }

    private function applyPlatformAuth(ControllerInterface $controller, string $method): void
    {
        $kernel = $this->kernel();

        (new ReflectionMethod($kernel, 'applyPlatformAuth'))->invoke($kernel, $controller, $method);
    }

    private function applyRouteAuth(ControllerInterface $controller, string $method): void
    {
        $kernel = $this->kernel();

        (new ReflectionMethod($kernel, 'applyRouteAuth'))->invoke($kernel, $controller, $method);
    }

    private function kernel(): WpHttpKernel
    {
        $psr17 = new Psr17Factory();

        return new WpHttpKernel(
            $this->createStub(ContainerInterface::class),
            new RouteCollection(),
            new RequestContext(),
            new HttpFoundationFactory(),
            new PsrHttpFactory($psr17, $psr17, $psr17, $psr17),
        );
    }
}

class FixtureNonceController implements ControllerInterface
{
    #[Nonce(action: 'do-thing')]
    public function guarded(): void {}

    #[Nonce(action: 'custom-action', param: 'custom_nonce')]
    public function customParam(): void {}

    #[Nonce(action: 'do-thing', require: false)]
    public function optional(): void {}

    public function open(): void {}

    public function handle(): void {}

    public function setContainer(ContainerInterface $container): void {}

    public function setRequest(Request $request): void {}

    public function preHandle(): void {}

    public function setRequireLogin(): void {}

    public function setRequireCapabilities(array $capabilities, string $context = 'system', int $instanceId = 0): void {}
}

#[Nonce(action: 'class-wide')]
final class FixtureClassNonceController extends FixtureNonceController
{
    public function anything(): void {}
}

trait FixtureOptOutNonceTrait
{
    #[Nonce(action: 'do-thing', require: false)]
    public function optional(): void {}
}

#[Nonce(action: 'class-wide')]
final class FixtureTraitOptOutNonceController extends FixtureNonceController
{
    use FixtureOptOutNonceTrait;
}

#[Nonce(action: 'class-wide')]
final class FixtureAliasedOptOutNonceController extends FixtureNonceController
{
    use FixtureOptOutNonceTrait {
        optional as skip;
    }
}

#[Nonce(action: 'class-wide')]
final class FixtureRewritingOptOutNonceController extends FixtureNonceController
{
    use FixtureOptOutNonceTrait;

    #[Nonce(action: 'do-thing', require: false)]
    public function optional(): void {}
}

#[Nonce(action: 'class-wide')]
final class FixtureOwnOptOutNonceController extends FixtureNonceController
{
    #[Nonce(action: 'do-thing', require: false)]
    public function optional(): void {}
}

#[Nonce(action: 'base')]
abstract class FixtureNonceBaseController extends FixtureNonceController
{
    #[Nonce(action: 'method')]
    public function save(): void {}

    public function other(): void {}
}

final class FixtureOverridingNonceChildController extends FixtureNonceBaseController
{
    public function save(): void {}
}

final class FixtureInheritingNonceChildController extends FixtureNonceBaseController {}

#[Nonce(action: 'trait-wide')]
trait FixtureClassNonceTrait {}

final class FixtureTraitClassNonceController extends FixtureNonceController
{
    use FixtureClassNonceTrait;

    public function other(): void {}
}

#[Nonce(require: false)]
final class FixtureOptOutChildOfNonceController extends FixtureNonceBaseController {}

interface FixtureNonceMethodContract
{
    #[Nonce(action: 'iface')]
    public function store(): void;
}

#[Nonce(action: 'iface-wide')]
interface FixtureNonceContract {}

final class FixtureInterfaceMethodNonceController extends FixtureNonceController implements FixtureNonceMethodContract
{
    public function store(): void {}
}

final class FixtureInterfaceNonceController extends FixtureNonceController implements FixtureNonceContract
{
    public function store(): void {}
}

#[Auth(capabilities: ['manage_options'])]
final class FixtureOwnAuthOnClassController extends FixtureNonceController
{
    public function act(): void {}
}

final class FixtureOwnAuthOnMethodController extends FixtureNonceController
{
    #[Auth]
    public function act(): void {}
}

#[Auth]
abstract class FixtureOwnAuthAncestorController extends FixtureNonceController {}

final class FixtureOwnAuthOnAncestorController extends FixtureOwnAuthAncestorController
{
    public function act(): void {}
}

#[Auth]
trait FixtureOwnAuthClassTrait {}

final class FixtureOwnAuthOnTraitController extends FixtureNonceController
{
    use FixtureOwnAuthClassTrait;

    public function act(): void {}
}

trait FixtureOwnAuthMethodTrait
{
    #[Auth]
    public function act(): void {}
}

final class FixtureOwnAuthOnTraitMethodController extends FixtureNonceController
{
    use FixtureOwnAuthMethodTrait;
}

trait FixtureOwnAuthGuardedTrait
{
    #[Auth]
    public function guarded(): void {}
}

final class FixtureOwnAuthOnAliasedTraitMethodController extends FixtureNonceController
{
    use FixtureOwnAuthGuardedTrait {
        guarded as act;
    }
}

#[Auth]
final class FixtureBaseAuthController extends AbstractWpController
{
    public function act(): void {}
}

final class FixtureOwnAuthOnAliasedTraitMethodRewrittenController extends FixtureNonceController
{
    use FixtureOwnAuthGuardedTrait {
        guarded as act;
    }

    public function act(): void {}
}

trait FixtureOwnAuthNestedAliasTrait
{
    use FixtureOwnAuthGuardedTrait {
        guarded as act;
    }

    public function act(): void {}
}

final class FixtureOwnAuthOnNestedAliasController extends FixtureNonceController
{
    use FixtureOwnAuthNestedAliasTrait;
}
