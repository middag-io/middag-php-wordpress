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
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Security\WpNonceVerifier;
use Middag\WordPress\Tests\Http\ConfigurableRestRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Request;

/**
 * WP-008 rule 28: the framework's access kit with REST requests the factory
 * converts from a `WP_REST_Request`; a valid token is the `wp_rest` nonce in
 * `X-WP-Nonce`, and a cookie caller is never stateless.
 *
 * @internal
 */
#[CoversClass(WpAuthenticator::class)]
#[CoversClass(WpNonceVerifier::class)]
#[CoversClass(WpRequestFactory::class)]
final class WpRestAccessConformanceTest extends AccessConformanceTestCase
{
    use WpAccessKit;

    #[Test]
    public function theKitRunsWithRestRequests(): void
    {
        $request = $this->request('POST');

        self::assertSame(WpSurface::Rest->value, $request->attributes->get(WpRequestFactory::SURFACE_ATTRIBUTE));
        self::assertFalse($this->wpAuthenticator()->isStateless($request), 'A cookie caller is not stateless.');
        self::assertSame($this->compiledGate(), $this->createGate($this->authenticator(), $this->capabilityChecker()));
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
        // A page nonce is not the REST nonce.
        self::assertSame(AccessOutcome::CsrfRejected, $this->compiledGate()->decide($requirements, $this->request('POST', 'access-kit:middag')));
        self::assertSame(AccessOutcome::Granted, $this->compiledGate()->decide($requirements, $this->request('POST', WpNonceVerifier::REST_ACTION)));
    }

    /**
     * @param null|string $nonceAction the action of the `X-WP-Nonce` the request carries
     */
    protected function request(string $method, ?string $nonceAction = null): Request
    {
        $GLOBALS['__wp_test_serving_rest'] = true;
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = '/wp-json/access-kit/v1/items';
        $rest = new ConfigurableRestRequest();
        $rest->set_method($method);

        if ($nonceAction !== null) {
            $rest->restHeaders = ['x_wp_nonce' => [wp_create_nonce($nonceAction)], 'origin' => ['https://example.test']];
        }

        return $this->factory()->fromRestRequest($rest);
    }
}
