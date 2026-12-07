<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Conformance;

use Middag\Framework\Http\Security\AccessOutcome;
use Middag\Framework\Http\Security\AccessRequirements;
use Middag\Framework\Http\Security\AccessSource;
use Middag\Framework\Http\Security\Conformance\AccessConformanceTestCase;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Security\WpCapabilityChecker;
use Middag\WordPress\Security\WpNonceVerifier;
use Middag\WordPress\Tests\Runtime\Fixture\AccessKitKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Request;

/**
 * WP-008 rule 28: the framework's access kit against the gate the fixture
 * plugin's container compiles, with admin requests the factory builds; a
 * valid token is the nonce of `<component>:<tokenId>`.
 *
 * The kit's `theIdKeepsItsTypeForAnIntegerAndForAUuid` is skipped at its
 * string ids: a WordPress user id is an integer.
 *
 * @internal
 */
#[CoversClass(WpAuthenticator::class)]
#[CoversClass(WpCapabilityChecker::class)]
#[CoversClass(WpNonceVerifier::class)]
final class WpKernelAccessConformanceTest extends AccessConformanceTestCase
{
    use WpAccessKit;

    #[Test]
    public function theKitRunsAgainstTheKernelContainer(): void
    {
        $gate = $this->compiledGate();

        self::assertSame($gate, $this->createGate($this->authenticator(), $this->capabilityChecker()));
        self::assertSame([WpAuthenticator::class, WpCapabilityChecker::class, WpNonceVerifier::class], array_map(
            static fn (string $port): string => (fn (): string => $this->{$port}::class)->call($gate),
            ['authenticator', 'capabilities', 'csrf'],
        ));
    }

    #[Test]
    public function theOrderIsLoginCapabilityCsrf(): void
    {
        $requirements = new AccessRequirements(true, [$this->requirement('known.capability')], AccessSource::Declared, false, 'middag');

        self::assertSame(AccessOutcome::LoginRequired, $this->compiledGate()->decide($requirements, $this->request('POST')));
        $this->actAsUser(7);
        self::assertSame(AccessOutcome::CapabilityDenied, $this->compiledGate()->decide($requirements, $this->request('POST')));
        $this->actAsUser(7, ['known.capability']);
        self::assertSame(AccessOutcome::CsrfRejected, $this->compiledGate()->decide($requirements, $this->request('POST')));
        self::assertSame(AccessOutcome::Granted, $this->compiledGate()->decide($requirements, $this->request('POST', signed: true)));
    }

    protected function request(string $method, bool $signed = false): Request
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=' . AccessKitKernel::COMPONENT;
        $_GET = ['page' => AccessKitKernel::COMPONENT];
        $_POST = $signed ? ['_wpnonce' => wp_create_nonce(AccessKitKernel::COMPONENT . ':middag')] : [];

        if ($signed) {
            $_SERVER['HTTP_ORIGIN'] = 'https://example.test';
        } else {
            unset($_SERVER['HTTP_ORIGIN']);
        }

        return $this->factory()->fromGlobals(WpSurface::Admin);
    }
}
