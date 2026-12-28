<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Bus;

use Middag\Framework\Bus\Attribute\Delivery;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Conformance\ConformanceCommand;
use Middag\Framework\Bus\DeliveryPolicies;
use Middag\Framework\Bus\Enum\OnLost;
use Middag\WordPress\Bus\WpFailureRoute;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;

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

    #[Test]
    public function aDeliveryThatDoesNotDecodeHasNoType(): void
    {
        self::assertFalse($this->route([])->holdsWhenLost('async', ['body' => 'x', 'headers' => ['type' => 'No\Such']]));
        self::assertSame([], $this->logger->records);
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
