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

use Closure;
use ReflectionFunctionAbstract;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolverInterface;
use Symfony\Component\HttpKernel\Controller\ControllerResolverInterface;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\HttpKernel;

/**
 * The status Symfony's `HttpKernel` gives a request whose controller reads it
 * with `$read`: a `RequestExceptionInterface` the request raises (an invalid
 * method override, an invalid JSON body) becomes its 400.
 *
 * @internal
 */
final class KernelStatus
{
    /**
     * @param Closure(Request): mixed $read
     */
    public static function of(Request $request, Closure $read): int
    {
        $controller = static function (Request $request) use ($read): Response {
            $read($request);

            return new Response('read');
        };
        $kernel = new HttpKernel(
            new EventDispatcher(),
            new readonly class($controller) implements ControllerResolverInterface {
                public function __construct(private Closure $controller) {}

                public function getController(Request $request): callable|false
                {
                    return $this->controller;
                }
            },
            new RequestStack(),
            new readonly class implements ArgumentResolverInterface {
                public function getArguments(Request $request, callable $controller, ?ReflectionFunctionAbstract $reflector = null): array
                {
                    return [$request];
                }
            },
        );

        try {
            return $kernel->handle($request)->getStatusCode();
        } catch (HttpExceptionInterface $httpException) {
            // No listener renders it: the kernel's own mapping is the status.
            return $httpException->getStatusCode();
        }
    }
}
