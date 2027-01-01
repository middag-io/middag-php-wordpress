<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Bus;

use Middag\Framework\Bus\Attribute\Delivery;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Conformance\ConformanceCommand;
use Middag\Framework\Bus\DeliveryPolicies;
use Middag\Framework\Bus\Enum\OnLost;
use Middag\WordPress\Bus\WpFailureRoute;
use Middag\WordPress\Bus\WpRedelivery;
use Middag\WordPress\Tests\Bus\Fixture\BusWiring;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * What happens to a lost delivery: the application decides, then the type,
 * and a type that says nothing runs again and is named once in the log.
 *
 * @internal
 */
final class WpFailureRouteTest extends TestCase
{
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
    }

    #[Test]
    public function theApplicationHoldsATypeThatSaysNothing(): void
    {
        self::assertTrue($this->route([ConformanceCommand::class => new Delivery(OnLost::Hold)])->holdsWhenLost('async', $this->argument()));
        self::assertSame([], $this->logger->records);
    }

    #[Test]
    public function aTypeThatRepeatsByChoiceIsNotNamedInTheLog(): void
    {
        self::assertFalse($this->route([ConformanceCommand::class => new Delivery(OnLost::Repeat)])->holdsWhenLost('async', $this->argument()));
        self::assertSame([], $this->logger->records);
    }

    #[Test]
    public function aTypeThatSaysNothingRunsAgainAndIsNamedOnce(): void
    {
        $route = $this->route([]);

        self::assertFalse($route->holdsWhenLost('async', $this->argument()));
        self::assertFalse($route->holdsWhenLost('async', $this->argument()));
        self::assertCount(1, $this->logger->records);
    }

    /** Each run is another process, so the first loss of a message is known by its count. */
    #[Test]
    public function theTypeIsToldOnlyInTheFirstLossOfAMessageThatBegan(): void
    {
        self::assertFalse($this->route([])->holdsWhenLost('async', ['redelivery' => 1] + $this->argument()));
        self::assertFalse($this->route([])->holdsWhenLost('async', ['redelivery' => 2, 'lease' => 'abcd1234'] + $this->argument()));
        self::assertFalse($this->route([])->holdsWhenLost('async', $this->argument(), false));
        self::assertSame([], $this->logger->records);

        self::assertFalse($this->route([])->holdsWhenLost('async', ['redelivery' => 1, 'lease' => 'abcd1234'] + $this->argument()));
        self::assertCount(1, $this->logger->records);
    }

    #[Test]
    public function aDeliveryThatDoesNotDecodeHasNoType(): void
    {
        self::assertFalse($this->route([])->holdsWhenLost('async', ['body' => 'x', 'headers' => ['type' => 'No\Such']]));
        self::assertSame([], $this->logger->records);
    }

    /**
     * A lost delivery counts as a failed attempt of its type: each one waits what
     * the type says, and after the last one there is no other.
     */
    #[Test]
    public function aLostDeliveryHasTheAttemptsAndTheWaitsOfItsType(): void
    {
        $wiring = new BusWiring();
        $route = $wiring->route(new MultiplierRetryStrategy(3, 30_000, 2, 0, 0.0));
        $argument = $wiring->argument(new Envelope(new ConformanceCommand('m')));
        $waits = [];

        while (\count($waits) < 20 && \is_array($next = $route->nextAttempt(BusWiring::TRANSPORT, $argument))) {
            $waits[] = $next['seconds'];
            $argument = $next['argument'];
        }

        self::assertFalse($next);
        self::assertSame([30, 60, 120], $waits);
        self::assertSame(3, RedeliveryStamp::getRetryCountFromEnvelope($wiring->serializer->decode(['body' => $argument['body'], 'headers' => $argument['headers']])));
    }

    #[Test]
    public function theCopyKeepsAHeaderThatTheSerializerDoesNotWrite(): void
    {
        $wiring = new BusWiring();
        $argument = $wiring->argument(new Envelope(new ConformanceCommand('m')));
        $argument['headers']['X-Of-The-Sender'] = 'kept';

        $next = $wiring->route($wiring->retry)->nextAttempt(BusWiring::TRANSPORT, $argument);

        self::assertIsArray($next);
        self::assertSame('kept', $next['argument']['headers']['X-Of-The-Sender'] ?? null);
    }

    #[Test]
    public function nothingCountsADeliveryThatDoesNotDecodeOrATransportWithNoStrategy(): void
    {
        $wiring = new BusWiring();
        $argument = $wiring->argument(new Envelope(new ConformanceCommand('m')));

        self::assertNull($wiring->route()->nextAttempt(BusWiring::TRANSPORT, $argument));
        self::assertNull($wiring->route($wiring->retry)->nextAttempt('gone', $argument));
        self::assertNull($wiring->route($wiring->retry)->nextAttempt(BusWiring::TRANSPORT, ['body' => '{', 'headers' => []]));
    }

    /**
     * What a copy adds always fits in what the transport leaves free.
     */
    #[Test]
    public function theCountOfTheAttemptsFitsInTheReserveOfACopy(): void
    {
        $wiring = new BusWiring();
        $argument = $wiring->argument(new Envelope(new ConformanceCommand('m')));
        $route = $wiring->route(new MultiplierRetryStrategy(20));
        $copy = $argument;

        for ($loss = 1; $loss <= 20; ++$loss) {
            $next = $route->nextAttempt(BusWiring::TRANSPORT, $copy);
            self::assertIsArray($next);
            $copy = $next['argument'];
        }

        $added = \strlen((string) wp_json_encode([WpRedelivery::copy($copy, 20, 9_999_999_999)])) - \strlen((string) wp_json_encode([$argument]));

        self::assertLessThanOrEqual(WpRedelivery::COPY_RESERVE, $added);
    }

    /**
     * @param array<class-string, Delivery> $declared
     */
    private function route(array $declared): WpFailureRoute
    {
        return new WpFailureRoute(new ServiceLocator([]), new CommandSerializer(), $this->logger, policies: new DeliveryPolicies($declared));
    }

    /**
     * @return array<string, mixed>
     */
    private function argument(): array
    {
        return (new CommandSerializer())->encode(new Envelope(new ConformanceCommand('x')));
    }
}
