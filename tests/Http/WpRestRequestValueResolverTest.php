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

use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpRestRequestValueResolver;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpProductOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use WP_REST_Request;

/**
 * WP-007, rule 8: an action argument typed `WP_REST_Request` is the object
 * the factory put in the converted request's attribute; anything else is left
 * to the next resolver.
 *
 * @internal
 */
#[CoversClass(WpRestRequestValueResolver::class)]
final class WpRestRequestValueResolverTest extends TestCase
{
    #[Test]
    public function resolvesTheWordPressObjectFromTheAttribute(): void
    {
        $rest = new ConfigurableRestRequest();
        $request = new Request(attributes: [WpRequestFactory::REST_REQUEST_ATTRIBUTE => $rest]);

        $resolved = (new WpRestRequestValueResolver())->resolve($request, $this->argument(WP_REST_Request::class));

        self::assertSame([$rest], $resolved);
    }

    #[Test]
    public function aSubclassTypeIsResolvedOnlyByAnInstanceOfIt(): void
    {
        $request = new Request(attributes: [WpRequestFactory::REST_REQUEST_ATTRIBUTE => new WP_REST_Request()]);

        self::assertSame([], (new WpRestRequestValueResolver())->resolve($request, $this->argument(ConfigurableRestRequest::class)));
    }

    #[Test]
    public function aRequestWithoutTheAttributeOrAnotherTypeIsLeftToTheNextResolver(): void
    {
        $resolver = new WpRestRequestValueResolver();

        self::assertSame([], $resolver->resolve(new Request(), $this->argument(WP_REST_Request::class)));
        self::assertSame([], $resolver->resolve(new Request(attributes: [WpRequestFactory::REST_REQUEST_ATTRIBUTE => 'forged']), $this->argument(WP_REST_Request::class)));
        self::assertSame([], $resolver->resolve(new Request(attributes: [WpRequestFactory::REST_REQUEST_ATTRIBUTE => new WP_REST_Request()]), $this->argument(Request::class)));
        self::assertSame([], $resolver->resolve(new Request(attributes: [WpRequestFactory::REST_REQUEST_ATTRIBUTE => new WP_REST_Request()]), $this->argument(null)));
        self::assertSame([], $resolver->resolve(new Request(attributes: [WpRequestFactory::REST_REQUEST_ATTRIBUTE => new WP_REST_Request()]), new ArgumentMetadata('rest', WP_REST_Request::class, true, false, null)));
    }

    #[Test]
    public function theBootstrapTagsItAsAnArgumentValueResolverAtPriority110(): void
    {
        $builder = new ContainerBuilder();
        (new WpBootstrap(
            new WpComponentContext('acme', '1.0.0'),
            new WpProductOptions(pluginFile: __DIR__ . '/acme.php', componentName: 'acme', tablePrefix: 'acme_'),
        ))->configure($builder);

        self::assertTrue($builder->hasDefinition(WpRestRequestValueResolver::class));
        self::assertSame(
            [['priority' => 110, 'name' => WpRestRequestValueResolver::class]],
            $builder->getDefinition(WpRestRequestValueResolver::class)->getTag('controller.argument_value_resolver'),
        );
    }

    private function argument(?string $type): ArgumentMetadata
    {
        return new ArgumentMetadata('rest', $type, false, false, null);
    }
}
