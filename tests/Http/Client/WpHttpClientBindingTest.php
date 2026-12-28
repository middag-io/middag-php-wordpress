<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Client;

use Middag\Framework\Http\Client\GuardedHttpClient;
use Middag\Framework\Http\Client\RequestIdHttpClient;
use Middag\Framework\Observability\RequestId;
use Middag\WordPress\Http\Client\WpDestinationGuard;
use Middag\WordPress\Http\Client\WpHttpClientFactory;
use Middag\WordPress\Http\Client\WpHttpOptions;
use Middag\WordPress\Http\Client\WpSiteProxyHttpClient;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpPluginOptions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * WP-012 rule 14: the client is the framework's GuardedHttpClient with the
 * WordPress destination guard behind the site-proxy lock, bound as
 * HttpClientInterface by the runtime factory, and no class of src/ wraps
 * WP_Http or calls wp_remote_*().
 *
 * @internal
 */
final class WpHttpClientBindingTest extends TestCase
{
    #[Test]
    public function isGuardedClientAndNothingWrapsWpHttp(): void
    {
        $builder = new ContainerBuilder();
        $pluginFile = '/var/www/wp-content/plugins/acme/acme.php';
        (new WpBootstrap(new WpComponentContext('acme', '1.0.0', \dirname($pluginFile)), new WpPluginOptions($pluginFile, 'acme', 'acme_')))->configure($builder);

        $definition = $builder->findDefinition(HttpClientInterface::class);
        self::assertSame([WpHttpClientFactory::class, 'create'], $definition->getFactory());
        self::assertEquals([new Reference(RequestId::class)], $definition->getArguments());
        self::assertInstanceOf(RequestIdHttpClient::class, WpHttpClientFactory::create(new RequestId()));

        $client = WpHttpClientFactory::build(new WpHttpOptions(), new WpDestinationGuard(static fn (): array => []));
        // The site-proxy lock in front, the framework's guarded client behind it.
        self::assertInstanceOf(WpSiteProxyHttpClient::class, $client);
        $guarded = (new ReflectionProperty(WpSiteProxyHttpClient::class, 'client'))->getValue($client);
        self::assertInstanceOf(GuardedHttpClient::class, $guarded);
        self::assertInstanceOf(WpDestinationGuard::class, (new ReflectionProperty(GuardedHttpClient::class, 'guard'))->getValue($guarded));

        $offenders = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(\dirname(__DIR__, 3) . '/src', RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());

            // The guard asks WP_Http::block_request() and the options read the WordPress settings of WP_Http (WP-012 rule 3).
            if (!\in_array($file->getFilename(), ['WpDestinationGuard.php', 'WpHttpOptions.php'], true) && preg_match('/\b(?:wp_remote_\w+|wp_safe_remote_\w+|_wp_http_get_object|WP_Http|WP_HTTP_Requests_Response|http_api_curl)\b/', $source) === 1) {
                $offenders[] = $file->getFilename();
            }

            if (preg_match('/\bclass\s+\w*HttpClient\b/', $source) === 1 && !\in_array($file->getFilename(), ['WpHttpClientFactory.php', 'WpSiteProxyHttpClient.php'], true)) {
                $offenders[] = $file->getFilename() . ' (client class)';
            }
        }

        self::assertSame([], $offenders, "Only the framework's guarded client is the HTTP client of the adapter.");
    }
}
