<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http;

use Middag\WordPress\Runtime\WpBootstrap;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use WP_REST_Request;

/**
 * Resolves an action argument typed `WP_REST_Request` (WP-007, rule 8).
 *
 * The value is the WordPress object the route callback received, read from
 * {@see WpRequestFactory::REST_REQUEST_ATTRIBUTE} of the converted request,
 * which only the factory sets. On a request without it (admin, front end) or
 * for any other type the argument is left to the next resolver, so a
 * nullable or defaulted `WP_REST_Request` argument gets its default there.
 *
 * Tagged `controller.argument_value_resolver` at priority 110 by
 * {@see WpBootstrap::configure()}.
 *
 * @internal
 */
final readonly class WpRestRequestValueResolver implements ValueResolverInterface
{
    /** The tag of the framework's argument value resolvers. */
    public const string TAG = 'controller.argument_value_resolver';

    /** The priority of the tag: with the framework's own resolvers of objects, after `Request` and session. */
    public const int PRIORITY = 110;

    /**
     * @return list<WP_REST_Request>
     */
    public function resolve(Request $request, ArgumentMetadata $argument): array
    {
        $type = $argument->getType();

        if ($argument->isVariadic() || $type === null || !is_a($type, WP_REST_Request::class, true)) {
            return [];
        }

        $rest = $request->attributes->get(WpRequestFactory::REST_REQUEST_ATTRIBUTE);

        return $rest instanceof $type ? [$rest] : [];
    }
}
