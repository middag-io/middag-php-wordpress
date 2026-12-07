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

use ArrayObject;
use Middag\Framework\Kernel\Container\HostVisibilityPass;
use Middag\WordPress\Http\Client\WpHttpClientFactory;
use Middag\WordPress\Tests\Runtime\DumpTestCase;
use Middag\WordPress\Tests\Runtime\Fixture\DumpKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * WP-012 rule 14: the client is built by a runtime factory, so the dump
 * holds the call and no proxy or TLS option.
 *
 * @internal
 */
#[CoversClass(WpHttpClientFactory::class)]
final class WpHttpClientFactoryTest extends DumpTestCase
{
    private const string MARKER = 'tls-marker-51c2';

    protected function tearDown(): void
    {
        unset($GLOBALS['__middag_test_wp_filters'], $GLOBALS['__wp_test_options']);
        DumpKernel::$change = null;
        parent::tearDown();
    }

    #[Test]
    public function theDumpHoldsTheCallAndNoOption(): void
    {
        $GLOBALS['__middag_test_wp_filters'] = ['https_ssl_verify' => '/srv/' . self::MARKER . '/bundle.crt'];
        $GLOBALS['__wp_test_options'] = ['siteurl' => 'https://' . self::MARKER . '.test', 'home' => 'https://' . self::MARKER . '.test'];

        // A service of the product that uses the client, so the dump holds its definition.
        DumpKernel::$change = static function (ContainerBuilder $builder): void {
            $builder->register('dumped.http_user', ArrayObject::class)
                ->setArguments([[new Reference(HttpClientInterface::class)]])
                ->addTag(HostVisibilityPass::HOST_ENTRY_TAG);
        };

        DumpKernel::init();

        $files = $this->dumpFiles();
        self::assertCount(1, $files);
        $dump = (string) file_get_contents($files[0]);

        self::assertStringContainsString(WpHttpClientFactory::class . '::create()', $dump);
        self::assertStringNotContainsString(self::MARKER, $dump);

        foreach (["'cafile'", "'proxy'", "'no_proxy'", "'verify_peer'", "'local_cert'", 'WP_PROXY_'] as $option) {
            self::assertStringNotContainsString($option, $dump, $option . ' is in the dump.');
        }
    }
}
