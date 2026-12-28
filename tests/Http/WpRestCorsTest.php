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

use Middag\Framework\Http\Attribute\Cors;
use Middag\WordPress\Http\WpRestCors;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * WP-008, rule 17: the CORS headers of a REST route of the kernel come only
 * from its `#[Cors]`, with the framework's semantics.
 *
 * @internal
 */
final class WpRestCorsTest extends TestCase
{
    #[Test]
    public function aRouteWithoutCorsGetsNoHeader(): void
    {
        self::assertNull(WpRestCors::policy(CorsController::class, 'none'));
        self::assertSame([], WpRestCors::actual(null, 'https://good.example'));
        self::assertSame([], WpRestCors::preflight(null, 'https://good.example', 'GET'));
    }

    #[Test]
    public function theMethodPolicyWinsOverTheClassPolicy(): void
    {
        self::assertSame(['https://good.example'], WpRestCors::policy(CorsController::class, 'listed')?->origins);
        self::assertSame(['https://class.example'], WpRestCors::policy(ClassCorsController::class, 'show')?->origins);
    }

    /**
     * As the framework reads it, so a route has one policy on every host.
     */
    #[Test]
    public function thePolicyOfAParentClassOrOfATraitHolds(): void
    {
        self::assertSame(['https://class.example'], WpRestCors::policy(InheritedCorsController::class, 'show')?->origins);
        self::assertSame(['https://method.example'], WpRestCors::policy(RewrittenCorsController::class, 'read')?->origins, 'a method that is written again keeps the one it had');
        self::assertSame(['https://trait.example'], WpRestCors::policy(TraitCorsController::class, 'read')?->origins);
        self::assertNull(WpRestCors::policy('No\Such\Controller', 'read'));
    }

    #[Test]
    public function onlyAListedOriginIsEchoed(): void
    {
        $cors = new Cors(origins: ['https://good.example'], exposeHeaders: ['X-Total']);

        self::assertSame([], WpRestCors::actual($cors, 'https://evil.example'));
        self::assertSame([], WpRestCors::actual($cors, 'https://good.example.evil.example'));
        self::assertSame([], WpRestCors::actual($cors, null));
        self::assertSame(
            ['Access-Control-Allow-Origin' => 'https://good.example', 'Access-Control-Expose-Headers' => 'X-Total'],
            WpRestCors::actual($cors, 'https://good.example'),
        );
    }

    #[Test]
    public function aPolicyThatNamesNoSiteOpensToNone(): void
    {
        self::assertSame([], WpRestCors::actual(new Cors(), 'https://any.example'));
        self::assertSame([], WpRestCors::preflight(new Cors(), 'https://any.example', 'GET'));
    }

    #[Test]
    public function credentialsAreAllowedOnlyWhenDeclared(): void
    {
        $with = new Cors(origins: ['https://good.example'], credentials: true);

        self::assertSame(
            ['Access-Control-Allow-Origin' => 'https://good.example', 'Access-Control-Allow-Credentials' => 'true'],
            WpRestCors::actual($with, 'https://good.example'),
        );
        self::assertSame(['Access-Control-Allow-Origin' => '*'], WpRestCors::actual(new Cors(['*']), 'https://any.example'));
        self::assertSame([], WpRestCors::actual(new Cors(['*']), null));
    }

    #[Test]
    public function aPreflightAnswersOnlyAnAllowedOriginAndMethod(): void
    {
        $cors = new Cors(origins: ['https://good.example'], methods: ['get', 'POST'], headers: ['Content-Type', 'X-WP-Nonce'], credentials: true, maxAge: 600);

        self::assertSame([], WpRestCors::preflight($cors, 'https://evil.example', 'GET'));
        self::assertSame([], WpRestCors::preflight($cors, 'https://good.example', 'DELETE'));
        self::assertSame([
            'Access-Control-Allow-Origin' => 'https://good.example',
            'Access-Control-Allow-Methods' => 'GET, POST',
            'Access-Control-Allow-Headers' => 'Content-Type, X-WP-Nonce',
            'Access-Control-Allow-Credentials' => 'true',
            'Access-Control-Max-Age' => '600',
        ], WpRestCors::preflight($cors, 'https://good.example', 'POST'));
        self::assertSame(
            ['Access-Control-Allow-Origin' => '*', 'Access-Control-Allow-Methods' => 'PATCH'],
            WpRestCors::preflight(new Cors(['*']), 'https://any.example', 'PATCH'),
        );
    }
}

/** @internal */
final class CorsController
{
    public function none(): void {}

    #[Cors(origins: ['https://good.example'])]
    public function listed(): void {}
}

/** @internal */
#[Cors(origins: ['https://class.example'])]
class ClassCorsController
{
    public function show(): void {}
}

/** @internal */
final class InheritedCorsController extends ClassCorsController {}

/** @internal */
#[Cors(origins: ['https://class.example'])]
class ParentCorsController
{
    #[Cors(origins: ['https://method.example'])]
    public function read(): void {}
}

/** @internal */
final class RewrittenCorsController extends ParentCorsController
{
    public function read(): void {}
}

/** @internal */
trait ReadsWithCors
{
    #[Cors(origins: ['https://trait.example'])]
    public function read(): void {}
}

/** @internal */
final class TraitCorsController
{
    use ReadsWithCors;
}
