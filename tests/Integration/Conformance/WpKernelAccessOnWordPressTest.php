<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Conformance;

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
 * WP-008 rule 28 on a real WordPress: the framework's access kit against
 * the gate the fixture plugin compiles, with admin requests the factory
 * builds, real users and WordPress's nonces.
 *
 * @internal
 */
#[CoversClass(WpAuthenticator::class)]
#[CoversClass(WpCapabilityChecker::class)]
#[CoversClass(WpNonceVerifier::class)]
final class WpKernelAccessOnWordPressTest extends AccessConformanceTestCase
{
    use RealWordPressAccessKit;

    #[Test]
    public function theKitRunsOnARealWordPress(): void
    {
        $requirements = new AccessRequirements(true, [$this->requirement('known.capability')], AccessSource::Declared, false, 'middag');

        $this->actAsUser(1);
        self::assertTrue(current_user_can('manage_options'));
        self::assertSame(AccessOutcome::CapabilityDenied, $this->compiledGate()->decide($requirements, $this->request('POST', signed: true)));

        $this->actAsUser(42, ['known.capability']);
        self::assertSame(42, get_current_user_id());
        self::assertTrue(current_user_can(AccessKitKernel::CAPABILITIES['known.capability']));
        self::assertSame(AccessOutcome::CsrfRejected, $this->compiledGate()->decide($requirements, $this->request('POST')));
        self::assertSame(AccessOutcome::Granted, $this->compiledGate()->decide($requirements, $this->request('POST', signed: true)));

        // A nonce is bound to its user.
        $signed = $this->request('POST', signed: true);
        $this->actAsUser(1, ['known.capability']);
        self::assertSame(AccessOutcome::CsrfRejected, $this->compiledGate()->decide($requirements, $signed));
    }

    protected function request(string $method, bool $signed = false): Request
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=' . AccessKitKernel::COMPONENT;
        $_GET = ['page' => AccessKitKernel::COMPONENT];
        $_POST = $signed ? ['_wpnonce' => wp_create_nonce(AccessKitKernel::COMPONENT . ':middag')] : [];
        $_SERVER['HTTP_ORIGIN'] = $this->origin();

        return $this->factory()->fromGlobals(WpSurface::Admin);
    }
}
