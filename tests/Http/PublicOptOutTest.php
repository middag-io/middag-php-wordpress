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

use LogicException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\WordPress\Http\WpRestKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;
use WP_Error;

/**
 * WP-008, rule 5: `#[Auth(login: false)]` counts only in the body of the
 * concrete controller; `#[Auth]` on an interface is refused.
 *
 * @internal
 */
#[CoversClass(WpRestKernel::class)]
final class PublicOptOutTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_did_action'] = ['init' => 1];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://example.test', 'siteurl' => 'https://example.test'];
        $GLOBALS['__wp_test_rest_routes'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_did_action'], $GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_rest_routes'], $GLOBALS['__wp_test_filters']);
    }

    #[Test]
    public function onlyTheConcreteBodyOptsOut(): void
    {
        self::assertTrue($this->anonymous(ConcreteClassOptOutController::class, 'index'));
        self::assertTrue($this->anonymous(ConcreteMethodOptOutController::class, 'index'));
    }

    #[Test]
    public function anAncestorTraitOrInheritedOptOutIsIgnored(): void
    {
        foreach ([[AncestorOptOutController::class, 'index'], [TraitOptOutController::class, 'index'], [InheritedMethodOptOutController::class, 'index']] as [$class, $action]) {
            $result = $this->anonymous($class, $action);

            self::assertInstanceOf(WP_Error::class, $result, $class);
            self::assertSame('unauthorized', $result->get_error_code(), $class);
        }
    }

    #[Test]
    public function authOnAnInterfaceIsRefused(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $levels = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->levels[] = (string) $level;
            }
        };
        $kernel = RestKernelHarness::kernel(logger: $logger);

        try {
            $kernel->registerRoute('acme/v1', '/x', ['GET'], InterfaceAuthController::class, 'index');
            self::fail('#[Auth] on an interface was registered.');
        } catch (LogicException) {
            self::assertSame([], $GLOBALS['__wp_test_rest_routes']);
        }

        $result = $kernel->authorize(InterfaceAuthController::class, 'index', new ConfigurableRestRequest());
        self::assertInstanceOf(WP_Error::class, $result);
        self::assertSame('forbidden', $result->get_error_code());
        self::assertSame(['critical'], $logger->levels);
    }

    /**
     * @param class-string $class
     */
    private function anonymous(string $class, string $action): true|WP_Error
    {
        return RestKernelHarness::kernel()->authorize($class, $action, new ConfigurableRestRequest());
    }
}

/** @internal */
#[Auth(login: false)]
final class ConcreteClassOptOutController
{
    public function index(): void {}
}

/** @internal */
final class ConcreteMethodOptOutController
{
    #[Auth(login: false)]
    public function index(): void {}
}

/** @internal */
#[Auth(login: false)]
abstract class OptedOutAncestor
{
    #[Auth(login: false)]
    public function index(): void {}
}

/** @internal */
final class AncestorOptOutController extends OptedOutAncestor {}

/** @internal */
trait OptsOut
{
    #[Auth(login: false)]
    public function index(): void {}
}

/** @internal */
final class TraitOptOutController
{
    use OptsOut;
}

/** @internal */
abstract class OptedOutMethodAncestor
{
    #[Auth(login: false)]
    public function index(): void {}
}

/** @internal */
final class InheritedMethodOptOutController extends OptedOutMethodAncestor {}

/** @internal */
interface DeclaresAuth
{
    #[Auth(login: false)]
    public function index(): void;
}

/** @internal */
final class InterfaceAuthController implements DeclaresAuth
{
    public function index(): void {}
}
