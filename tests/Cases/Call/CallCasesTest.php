<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Call;

use Middag\Framework\Tests\Cases\Call\CallAdapter;
use Middag\Framework\Tests\Cases\Call\Network;
use Middag\Framework\Tests\Cases\CaseSet;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\WordPress\Http\Client\WpDestinationGuard;
use Middag\WordPress\Http\Client\WpHttpClientFactory;
use Middag\WordPress\Http\Client\WpHttpOptions;
use Middag\WordPress\Tests\Cases\Host\Names;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;
use PHPUnit\Framework\Attributes\Test;
use ReflectionFunction;
use ReflectionProperty;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** @internal */
final class CallCasesTest extends WordPressTestCase
{
    protected function tearDown(): void
    {
        Names::$of = null;
        parent::tearDown();
    }

    /** What h02 and h03 say of the limits of the library, at the exact byte: a body that fits is read, and is no JSON. */
    #[Test]
    public function aCallThatSaysNoLimitHasTheOnesOfTheLibrary(): void
    {
        $suite = CaseSet::named('call')->suite;
        $step = ['method' => 'GET', 'to' => 'https://api.example/orders'];
        $slow = (new CallAdapter($suite, ['net' => ['answers' => ['GET https://api.example/orders' => [['status' => 200, 'takes_ms' => 60_000]]]]], self::client(...)))->call($step);
        self::assertSame(['deadline_exceeded', 30_000], [$slow['code'], $slow['spent_ms']]);

        foreach ([[10 * 1024 * 1024, 'answer_not_understood'], [10 * 1024 * 1024 + 1, 'answer_too_large']] as [$bytes, $code]) {
            $large = (new CallAdapter($suite, ['net' => ['answers' => ['GET https://api.example/orders' => [['status' => 200, 'bytes' => $bytes]]]]], self::client(...)))->call($step);
            self::assertSame($code, $large['code']);
        }
    }

    protected static function set(): string
    {
        return 'call';
    }

    protected static function known(): array
    {
        $again = 'The client that a plugin receives makes each call once: it repeats nothing, with a key or without. Work that has to be tried again goes to the queue.';

        return self::ofTheFramework('h34', 'h36', 'h37') + [
            'h07' => new Known(Outcome::Missing, $again, [1 => ['code', 'spent_ms', 'tries']]),
            'h12' => new Known(Outcome::NotHere, 'The name is asked twice, by the check of WordPress and by the one of the library, and the second answer of the case is inside: it is refused. Nothing goes to an address that was not checked.', [1 => ['outcome', 'code', 'arrived']]),
            'h26' => new Known(Outcome::Missing, $again, [1 => ['outcome', 'code', 'tries']]),
            'h27' => new Known(Outcome::Missing, $again, [1 => ['outcome', 'code', 'tries', 'arrived']]),
            'h29' => new Known(Outcome::Missing, $again, [1 => ['outcome', 'code', 'tries', 'spent_ms']]),
            'h30' => new Known(Outcome::Missing, $again, [1 => ['tries']]),
            'h31' => new Known(Outcome::Missing, $again, [1 => ['outcome', 'code', 'tries', 'spent_ms']]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): object
    {
        return new readonly class(new CallAdapter($suite, $case, self::client(...))) {
            public function __construct(private CallAdapter $calls) {}

            /**
             * @param array<string, mixed> $step
             *
             * @return array<string, mixed>
             */
            public function call(array $step): array
            {
                $end = $this->calls->call($step);

                // The refusal of WordPress, that comes before the one of the library.
                return str_starts_with($end['code'] ?? '', 'WordPress refuses the URL') ? ['outcome' => 'refused', 'code' => 'destination_refused'] + $end : $end;
            }
        };
    }

    /**
     * The client that a plugin receives, with the settings of the site. Only the
     * network and the names are the ones of the case.
     *
     * @param list<string> $trusts the hosts inside that the site names, by the filter of WordPress
     */
    private static function client(Network $network, array $trusts): HttpClientInterface
    {
        if (function_exists('gethostbyname') && (new ReflectionFunction('gethostbyname'))->isInternal()) {
            self::markTestSkipped('Run with php -d disable_functions=gethostbyname: WordPress asks it for the address.');
        }

        Names::$of = static fn (string $host): array => array_values(array_filter($network->resolve($host), static fn (string $address): bool => !str_contains($address, ':')));
        remove_all_filters('http_request_host_is_external');
        add_filter('http_request_host_is_external', static fn (bool $external, string $host): bool => $external || in_array($host, $trusts, true), 10, 2);
        $settings = new WpHttpOptions(maxRedirects: CaseSet::named('call')->suite['rules']['hops']);
        $client = WpHttpClientFactory::build($settings, new WpDestinationGuard($network->resolve(...)));
        $guarded = (new ReflectionProperty($client, 'client'))->getValue($client);
        (new ReflectionProperty($guarded, 'client'))->setValue($guarded, new MockHttpClient($network->answer(...), null));

        return $client;
    }
}
