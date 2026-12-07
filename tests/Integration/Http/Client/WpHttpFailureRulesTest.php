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

use Middag\WordPress\Http\Client\WpHttpClientFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * WP-012 rule 18 on a real WordPress: a refusal and a transport failure are
 * TransportExceptionInterface, a 4xx or 5xx throws when the content is read
 * unless `getContent(false)` is used, and nothing returns null, a WP_Error
 * or a decoded error body.
 *
 * @internal
 */
#[CoversClass(WpHttpClientFactory::class)]
final class WpHttpFailureRulesTest extends GuardOnWordPressTestCase
{
    #[Test]
    public function followsSymfonyFailureRules(): void
    {
        $this->allow(['localhost']);
        $client = $this->client(['localhost' => ['127.0.0.1']]);

        $missing = $client->request('GET', $this->url('localhost', '/status/404'));
        self::assertInstanceOf(ResponseInterface::class, $missing);
        self::assertSame(404, $missing->getStatusCode());
        self::assertSame('status 404', $missing->getContent(false));

        try {
            $missing->getContent();
            self::fail('A 404 was read without an exception.');
        } catch (ClientExceptionInterface $clientException) {
            self::assertSame(404, $clientException->getResponse()->getStatusCode());
        }

        try {
            $client->request('GET', $this->url('localhost', '/status/503'))->getContent();
            self::fail('A 503 was read without an exception.');
        } catch (ServerExceptionInterface $serverException) {
            self::assertSame(503, $serverException->getResponse()->getStatusCode());
        }

        // A refusal and a transport failure are the same interface.
        $this->assertRefused(static fn (): int => $client->request('GET', 'http://169.254.169.254/')->getStatusCode(), 'refusal');

        $calls = [];
        $closed = $this->client(['localhost' => ['127.0.0.1']], $calls, 1.0);
        $this->filter('http_allowed_safe_ports', static fn (array $ports): array => [...$ports, 9], 20);

        try {
            $closed->request('GET', 'http://localhost:9/')->getStatusCode();
            self::fail('A closed port gave a status.');
        } catch (TransportExceptionInterface) {
            $this->addToAssertionCount(1);
        }
    }
}
