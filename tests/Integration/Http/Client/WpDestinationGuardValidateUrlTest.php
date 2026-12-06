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

use Middag\WordPress\Http\Client\WpDestinationGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpClient\Exception\TransportException;
use Throwable;

/**
 * WP-012 rule 16, step 1, on a real WordPress: what `wp_http_validate_url()`
 * refuses (a scheme other than http and https, user info, a port outside
 * `http_allowed_safe_ports`, a local IPv4 address) is refused before any
 * connection, and `http_request_host_is_external` allows a private host.
 *
 * @internal
 */
#[CoversClass(WpDestinationGuard::class)]
final class WpDestinationGuardValidateUrlTest extends GuardOnWordPressTestCase
{
    #[Test]
    public function refusesWhatWordPressRefusesAndHonoursTheAllowFilter(): void
    {
        $guard = new WpDestinationGuard(static fn (): array => ['93.184.215.14']);
        $port = self::$port;

        foreach (['file:///etc/passwd', 'gopher://127.0.0.1:' . $port . '/_x', 'ftp://127.0.0.1:' . $port . '/', 'dict://127.0.0.1:11211/stat', 'http://user:pass@' . self::HOME . '/', 'http://' . self::HOME . ':6379/', 'http://127.0.0.1/', 'http://[::1]/'] as $url) {
            try {
                $guard->pin((string) parse_url($url, PHP_URL_HOST), $url);
                self::fail('The guard let ' . $url . ' through.');
            } catch (TransportException) {
                $this->addToAssertionCount(1);
            }
        }

        // Through the client, a non-http scheme never reaches a transport.
        $client = $this->client([self::HOME => ['93.184.215.14']]);

        foreach (['file:///etc/passwd', 'gopher://127.0.0.1:' . $port . '/_x', 'ftp://127.0.0.1:' . $port . '/', 'dict://127.0.0.1:' . $port . '/stat'] as $url) {
            try {
                $client->request('GET', $url)->getStatusCode();
                self::fail('The client sent ' . $url);
            } catch (Throwable) {
                $this->addToAssertionCount(1);
            }
        }

        self::assertSame([], $this->hits());

        // A port the site did not allow is refused even for an allowed host.
        $this->allow(['localhost']);
        $closed = $this->client(['localhost' => ['127.0.0.1']]);
        $this->assertRefused(static fn (): int => $closed->request('GET', 'http://localhost:6379/')->getStatusCode(), 'port 6379');

        // The allow filter lets the site's internal service through.
        self::assertSame('ok v4', $closed->request('GET', $this->url('localhost', '/internal'))->getContent());
        self::assertSame(['v4 /internal'], $this->reached());
    }
}
