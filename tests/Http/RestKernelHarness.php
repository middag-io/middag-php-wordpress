<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http;

use Closure;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Http\Security\AccessGate;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpResponseEmitter;
use Middag\WordPress\Http\WpRestKernel;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Security\WpCapabilityChecker;
use Middag\WordPress\Security\WpCapabilityMap;
use Middag\WordPress\Security\WpNonceVerifier;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

require_once __DIR__ . '/../stubs/wp-request-stubs.php';

/**
 * Builds a {@see WpRestKernel} over the WordPress ports, the way the
 * bootstrap binds them: `WpAuthenticator`, `WpCapabilityChecker` over a map
 * and `WpNonceVerifier`, under `AccessDefault::RequireLogin`. The HTTP kernel
 * is a double that answers 200 with the action it was handed, so a test sees
 * whether the route callback ran.
 *
 * @internal
 */
final class RestKernelHarness
{
    public const string COMPONENT = 'acme';

    /** The capability map: domain key => WordPress capability. */
    public const array CAPABILITIES = ['items.view' => 'acme_items_view', 'items.edit' => 'acme_items_edit'];

    /**
     * @param bool $withAuthenticator false builds the gate without an authenticator (`AccessDefault::Public`)
     * @param bool $withChecker       false builds the kernel and the gate without a capability checker
     * @param bool $hostSession       true gives the verifier the host session storage, as the bootstrap does (WP-013)
     */
    public static function kernel(
        bool $withAuthenticator = true,
        bool $withChecker = true,
        ?LoggerInterface $logger = null,
        ?WpAuthenticator $authenticator = null,
        ?HttpKernelInterface $http = null,
        bool $hostSession = false,
        ?WpResponseEmitter $emitter = null,
    ): WpRestKernel {
        $authenticator ??= new WpAuthenticator(new NullLogger());
        $checker = $withChecker ? new WpCapabilityChecker(new WpCapabilityMap(self::CAPABILITIES, array_values(self::CAPABILITIES)), new NullLogger()) : null;
        $component = new WpComponentContext(self::COMPONENT, '1.0.0');
        $verifier = new WpNonceVerifier($component, $authenticator);

        if ($hostSession) {
            $verifier->useHostSession(new WpSessionStorage($component, new RequestStack(), $authenticator, new NullLogger()));
        }
        $gate = new AccessGate(
            $withAuthenticator ? $authenticator : null,
            $checker,
            $withAuthenticator ? AccessDefault::RequireLogin : AccessDefault::Public,
            $logger,
            $verifier,
        );

        return new WpRestKernel(
            $http ?? self::http(),
            $gate,
            new AccessRequirementReader(),
            new WpRequestFactory(false, $authenticator),
            $logger ?? new NullLogger(),
            $checker,
            $withAuthenticator ? $authenticator : null,
            $emitter,
        );
    }

    /**
     * An HTTP kernel double: answers 200 with the action it was handed.
     *
     * @param null|Closure(Request): Response $answer
     */
    public static function http(?Closure $answer = null): HttpKernelInterface
    {
        return new readonly class($answer) implements HttpKernelInterface {
            public function __construct(private ?Closure $answer) {}

            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                if ($this->answer instanceof Closure) {
                    return ($this->answer)($request);
                }

                $controller = $request->attributes->get('_controller');

                return new Response((string) json_encode(['ran' => \is_array($controller) ? $controller[1] : null]), 200, ['Content-Type' => 'application/json']);
            }
        };
    }
}
