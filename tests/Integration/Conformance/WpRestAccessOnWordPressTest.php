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
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Security\WpCapabilityChecker;
use Middag\WordPress\Security\WpNonceVerifier;
use Middag\WordPress\Tests\Runtime\Fixture\AccessKitKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Request;
use WP_REST_Request;

/**
 * WP-008 rule 28 on a real WordPress: the framework's access kit with the
 * requests the factory converts from a real `WP_REST_Request`, real users
 * and WordPress's nonces.
 *
 * @internal
 */
#[CoversClass(WpAuthenticator::class)]
#[CoversClass(WpCapabilityChecker::class)]
#[CoversClass(WpNonceVerifier::class)]
final class WpRestAccessOnWordPressTest extends AccessConformanceTestCase
{
    use RealWordPressAccessKit;

    #[Test]
    public function theKitRunsWithRealRestRequests(): void
    {
        $requirements = new AccessRequirements(true, [$this->requirement('known.capability')], AccessSource::Declared, false, 'middag');
        $this->actAsUser(42, ['known.capability']);

        $request = $this->request('POST', WpNonceVerifier::REST_ACTION);
        self::assertSame(WpSurface::Rest->value, $request->attributes->get(WpRequestFactory::SURFACE_ATTRIBUTE));
        self::assertSame(AccessOutcome::Granted, $this->compiledGate()->decide($requirements, $request));
        // A page nonce is not the REST nonce.
        self::assertSame(AccessOutcome::CsrfRejected, $this->compiledGate()->decide($requirements, $this->request('POST', AccessKitKernel::COMPONENT . ':middag')));
        self::assertSame(AccessOutcome::CsrfRejected, $this->compiledGate()->decide($requirements, $this->request('POST')));

        $this->actAsUser(1);
        self::assertSame(AccessOutcome::CapabilityDenied, $this->compiledGate()->decide($requirements, $this->request('POST', WpNonceVerifier::REST_ACTION)));
    }

    /**
     * @param null|string $nonceAction the action of the `X-WP-Nonce` the request carries
     */
    protected function request(string $method, ?string $nonceAction = null): Request
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = '/wp-json/access-kit/v1/items';
        $rest = new WP_REST_Request($method, '/access-kit/v1/items');
        $rest->set_header('Origin', $this->origin());

        if ($nonceAction !== null) {
            $rest->set_header('X-WP-Nonce', wp_create_nonce($nonceAction));
        }

        return $this->factory()->fromRestRequest($rest);
    }
}
