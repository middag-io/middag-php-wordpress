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

use Middag\WordPress\Http\ControllerMethodOrigin;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ControllerMethodOrigin::class)]
final class ControllerMethodOriginTest extends TestCase
{
    #[Test]
    public function aMethodWrittenInTheConcreteBodyIsDeclaredThere(): void
    {
        self::assertTrue(ControllerMethodOrigin::isDeclaredInBody(OriginPlainController::class, 'store'));
    }

    #[Test]
    public function anInheritedMethodIsNotDeclaredInTheBody(): void
    {
        self::assertFalse(ControllerMethodOrigin::isDeclaredInBody(OriginChildController::class, 'store'));
    }

    #[Test]
    public function aMethodImportedFromATraitIsNotDeclaredInTheBody(): void
    {
        self::assertFalse(ControllerMethodOrigin::isDeclaredInBody(OriginTraitController::class, 'store'));
    }

    #[Test]
    public function aMethodImportedFromANestedTraitIsNotDeclaredInTheBody(): void
    {
        self::assertFalse(ControllerMethodOrigin::isDeclaredInBody(OriginNestedTraitController::class, 'store'));
    }

    #[Test]
    public function aTraitMethodAliasedToTheActionIsNotDeclaredInTheBody(): void
    {
        self::assertFalse(ControllerMethodOrigin::isDeclaredInBody(OriginAliasController::class, 'receive'));
    }

    #[Test]
    public function aMethodTheConcreteClassRewritesOverATraitMethodIsDeclaredInTheBody(): void
    {
        self::assertTrue(ControllerMethodOrigin::isDeclaredInBody(OriginRewritingController::class, 'store'));
    }

    #[Test]
    public function theActionNameComparesCaseInsensitively(): void
    {
        self::assertTrue(ControllerMethodOrigin::isDeclaredInBody(OriginRewritingController::class, 'STORE'));
        self::assertFalse(ControllerMethodOrigin::isDeclaredInBody(OriginTraitController::class, 'STORE'));
    }

    #[Test]
    public function anUnknownActionIsNotDeclaredInTheBody(): void
    {
        self::assertFalse(ControllerMethodOrigin::isDeclaredInBody(OriginPlainController::class, 'missing'));
    }
}

class OriginPlainController
{
    public function store(): void {}
}

final class OriginChildController extends OriginPlainController {}

trait OriginStoreTrait
{
    public function store(): void {}
}

trait OriginOuterTrait
{
    use OriginStoreTrait;
}

final class OriginTraitController
{
    use OriginStoreTrait;
}

final class OriginNestedTraitController
{
    use OriginOuterTrait;
}

final class OriginAliasController
{
    use OriginStoreTrait {
        store as receive;
    }
}

final class OriginRewritingController
{
    use OriginStoreTrait;

    public function store(): void {}
}
