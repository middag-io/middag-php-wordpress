<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Http\Client;

use InvalidArgumentException;
use Middag\Framework\Http\Client\GuardedHttpClient;
use Middag\WordPress\Http\Client\WpDestinationGuard;
use Middag\WordPress\Http\Client\WpHttpOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * WP-012 rule 15 on a real WordPress: the bundle, the `https_ssl_verify`
 * filter, the defaults, and mutual TLS through Symfony's own options.
 *
 * @internal
 */
#[CoversClass(WpHttpOptions::class)]
final class WpHttpOptionsTest extends GuardOnWordPressTestCase
{
    #[Test]
    public function mapsBundleVerifyFilterAndDefaults(): void
    {
        $options = (new WpHttpOptions())->toArray();
        $bundle = ABSPATH . WPINC . '/certificates/ca-bundle.crt';

        self::assertSame($bundle, $options['cafile']);
        self::assertFileExists($options['cafile']);
        self::assertSame(5.0, $options['timeout']);
        self::assertSame(5, $options['max_redirects']);
        self::assertSame('*', $options['no_proxy']);
        self::assertArrayNotHasKey('verify_peer', $options);
        self::assertArrayNotHasKey('max_duration', $options);

        $seen = [];
        $this->filter('https_ssl_verify', static function (mixed $verify, string $url) use (&$seen): bool {
            $seen[] = [$verify, $url];

            return false;
        }, 10, 2);
        $off = (new WpHttpOptions(2.5, 1))->toArray();
        self::assertSame([[$bundle, '']], $seen, 'The filter gets the bundle and an empty URL, as WP_Http passes it.');
        self::assertFalse($off['verify_peer']);
        self::assertFalse($off['verify_host']);
        self::assertSame(2.5, $off['timeout']);
        self::assertSame(1, $off['max_redirects']);

        $this->filter('https_ssl_verify', static fn (): string => '/etc/ssl/site-bundle.pem', 20);
        $custom = (new WpHttpOptions())->toArray();
        self::assertSame('/etc/ssl/site-bundle.pem', $custom['cafile']);
        self::assertArrayNotHasKey('verify_peer', $custom);

        $this->expectException(InvalidArgumentException::class);
        new WpHttpOptions(0.0);
    }

    #[Test]
    public function mutualTlsUsesSymfonyOptionsOnly(): void
    {
        $seen = [];
        $inner = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen = $options;

            return new MockResponse('ok', ['primary_ip' => '93.184.215.14']);
        });
        $client = new GuardedHttpClient($inner, new WpDestinationGuard(static fn (): array => ['93.184.215.14']));
        $before = has_action('http_api_curl');

        $client->request('GET', 'http://' . self::HOME . '/mtls', ['local_cert' => '/srv/client.pem', 'local_pk' => '/srv/client.key', 'passphrase' => 'secret'])->getContent();

        self::assertSame('/srv/client.pem', $seen['local_cert']);
        self::assertSame('/srv/client.key', $seen['local_pk']);
        self::assertSame('secret', $seen['passphrase']);
        self::assertSame($before, has_action('http_api_curl'), 'An http_api_curl action was registered.');
        self::assertFalse(has_action('http_api_curl'));
    }
}
