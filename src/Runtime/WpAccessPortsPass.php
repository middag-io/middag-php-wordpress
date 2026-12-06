<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Runtime;

use LogicException;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Fails the compile when one of the three access ports is not bound (WP-004,
 * WP-008).
 *
 * The framework's access configuration derives the gate from what is bound:
 * without an authenticator the default becomes `Public` and the CSRF step
 * switches off, and without a capability checker only an action that declares
 * a capability fails the boot. A WordPress container never takes that
 * fallback: the authenticator, the capability checker and the CSRF verifier
 * must all be bound when the container compiles, or the boot fails closed and
 * the plugin stays inert (WP-011).
 *
 * It runs before the framework's access configuration, in
 * `TYPE_BEFORE_OPTIMIZATION`, so it sees the definitions after the product's
 * own `services()` and before any unused one is removed.
 *
 * @internal
 */
final readonly class WpAccessPortsPass implements CompilerPassInterface
{
    /** Above the framework's access configuration, which runs at priority 0. */
    public const int PRIORITY = 10;

    /** The ports the gate of a WordPress container decides with. */
    public const array PORTS = [
        AuthenticatorInterface::class,
        CapabilityCheckerInterface::class,
        CsrfTokenVerifierInterface::class,
    ];

    /**
     * @throws LogicException when an access port is not bound
     */
    public function process(ContainerBuilder $container): void
    {
        foreach (self::PORTS as $port) {
            if (!$container->hasDefinition($port) && !$container->hasAlias($port)) {
                throw new LogicException(sprintf(
                    'The access port %s is not bound: a WordPress container never lets the access gate fall back to a public default or switch the CSRF step off. Bind it, as WpBootstrap::configure() does.',
                    $port,
                ));
            }
        }
    }
}
