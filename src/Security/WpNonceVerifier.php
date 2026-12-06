<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Security;

use Middag\Framework\Http\Security\AbstractCsrfTokenVerifier;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Support\SecuritySupport;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

/**
 * The CSRF port on WordPress: the nonce is the token (WP-004).
 *
 * The framework decides when a request is checked (an unsafe method, after
 * login and capability), runs the same-origin check and accepts the request
 * when any candidate validates. This class supplies the token: the nonce of
 * `<componentName>:<tokenId>` on pages, so a page nonce of one plugin never
 * validates in another, and `wp_rest` on REST, the action WordPress gives
 * every plugin's REST client, so any `wp_rest` nonce of the user validates
 * there.
 *
 * @api
 */
final class WpNonceVerifier extends AbstractCsrfTokenVerifier
{
    /** The nonce field WordPress forms and REST clients send. */
    public const string NONCE_FIELD = '_wpnonce';

    /** The nonce header WordPress REST clients send. */
    public const string NONCE_HEADER = 'X-WP-Nonce';

    /** The action WordPress core verifies for a cookie-authenticated REST request. */
    public const string REST_ACTION = 'wp_rest';

    public function __construct(
        private readonly HostComponentContextInterface $component,
        private readonly WpAuthenticator $authenticator,
    ) {}

    public function getToken(Request $request, string $tokenId): string
    {
        return SecuritySupport::createNonce($this->actionFor($request, $tokenId));
    }

    /**
     * `wp_rest` for a REST request, `<componentName>:<tokenId>` for every other.
     */
    public function actionFor(Request $request, string $tokenId): string
    {
        if ($request->attributes->get(WpRequestFactory::SURFACE_ATTRIBUTE) === WpSurface::Rest->value) {
            return self::REST_ACTION;
        }

        return $this->component->componentName() . ':' . $tokenId;
    }

    /**
     * A GET action link carrying the nonce of `<componentName>:<tokenId>`.
     */
    public function actionUrl(string $url, string $tokenId): string
    {
        return wp_nonce_url($url, $this->component->componentName() . ':' . $tokenId);
    }

    /**
     * `X-WP-Nonce`, `_wpnonce` of the payload, `_wpnonce` of the query, then
     * the framework's `X-CSRF-Token`, `X-XSRF-TOKEN` and `_token`.
     *
     * @return list<string>
     */
    protected function candidates(Request $request): array
    {
        try {
            $payload = $request->getPayload()->all()[self::NONCE_FIELD] ?? null;
        } catch (Throwable) {
            $payload = null;
        }

        $values = [
            $request->headers->get(self::NONCE_HEADER),
            $payload,
            $request->query->all()[self::NONCE_FIELD] ?? null,
            ...parent::candidates($request),
        ];

        return array_values(array_unique(array_filter(
            $values,
            static fn (mixed $value): bool => \is_string($value) && $value !== '',
        )));
    }

    protected function isTokenValid(Request $request, string $tokenId, string $value): bool
    {
        return SecuritySupport::verifyNonce($value, $this->actionFor($request, $tokenId));
    }

    /**
     * A request WordPress authenticated with a non-cookie credential is not
     * subject to CSRF; only the authenticator says which one is (WP-004, rule 7).
     */
    protected function statelessRequestIsValid(Request $request, string $tokenId): ?bool
    {
        return $this->authenticator->isStateless($request) ? true : null;
    }
}
