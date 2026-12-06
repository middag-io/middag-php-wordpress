<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Inertia;

use Middag\Framework\Http\Inertia\InertiaRequestListener;
use Middag\Framework\Http\Inertia\SharedPropsProviderInterface;
use Middag\WordPress\Http\Inertia\InertiaAdapter;
use Middag\WordPress\Http\Inertia\WpInertiaConfiguration;
use Middag\WordPress\Runtime\WpComponentContext;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Serves one main request the way the product's kernel does: the framework's
 * Inertia listener writes the product's configuration, then the adapter
 * builds the response.
 */
trait InertiaHarness
{
    private ?InertiaRequestListener $listener = null;

    private ?RequestStack $stack = null;

    /**
     * @param array<string, string>                       $headers
     * @param array<string, SharedPropsProviderInterface> $providers
     */
    private function serve(WpComponentContext $context, array $headers = [], string $uri = '/wp-admin/admin.php?page=middag', array $providers = []): InertiaAdapter
    {
        $request = Request::create($uri, 'GET');

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        $this->stack = new RequestStack();
        $this->stack->push($request);

        $this->listener = new InertiaRequestListener($this->stack, WpInertiaConfiguration::create($context), null, $providers);
        $this->listener->onRequest(new RequestEvent($this->kernelStub(), $request, HttpKernelInterface::MAIN_REQUEST));

        return new InertiaAdapter($context, $this->stack, $this->listener);
    }

    private function kernelStub(): HttpKernelInterface
    {
        return new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response();
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function page(Response $response): array
    {
        return (array) json_decode((string) $response->getContent(), true);
    }
}
