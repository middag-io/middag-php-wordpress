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

use Middag\Framework\Bus\Conformance\ConformanceCommand;
use Middag\Framework\Bus\Conformance\ConformanceCommandHandler;
use Middag\Framework\Bus\Context\Impersonation;
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Bus\DependencyInjection\MessengerConfigurator;
use Middag\Framework\Bus\DependencyInjection\MessengerDefinitions;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\WordPress\Bus\DependencyInjection\WpMessengerPass;
use Middag\WordPress\Bus\WpUserContextMiddleware;
use Middag\WordPress\Tests\Bus\Fixture\BusWiring;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use WP_User;

/**
 * WP-010, rule 11: the user of a received message is set before every handler
 * and restored after it; an invalid or unknown user is unrecoverable and goes
 * to the failure transport through the official listener, its stamp unchanged.
 *
 * @internal
 */
final class WpUserContextMiddlewareTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_userdata'] = [42 => new WP_User()];
        $GLOBALS['__wp_test_current_user'] = new WP_User();
        $GLOBALS['__wp_test_current_user']->ID = 5;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_userdata'], $GLOBALS['__wp_test_current_user'], $GLOBALS['__wp_test_set_user']);
    }

    #[Test]
    public function isInsertedBetweenFailedMessageProcessingAndSendMessage(): void
    {
        $builder = new ContainerBuilder();
        MessengerDefinitions::register($builder);
        MessengerConfigurator::configure($builder, new MessengerOptions());

        (new WpMessengerPass('acme', null))->process($builder);

        $ids = array_column((array) $builder->getParameter(MessengerConfigurator::DEFAULT_BUS . '.middleware'), 'id');
        $position = array_search(WpUserContextMiddleware::ID, $ids, true);

        self::assertIsInt($position);
        self::assertSame('failed_message_processing_middleware', $ids[$position - 1]);
        self::assertSame('send_message', $ids[$position + 1]);
        self::assertSame(WpUserContextMiddleware::class, $builder->getDefinition('messenger.middleware.' . WpUserContextMiddleware::ID)->getClass());
    }

    #[Test]
    #[DataProvider('invalidUsers')]
    public function anInvalidUserIsUnrecoverable(int|string $user): void
    {
        $this->assertGoesToTheFailureTransport($user);
    }

    /**
     * @return iterable<string, array{int|string}>
     */
    public static function invalidUsers(): iterable
    {
        yield 'a UUID is not a WordPress user' => ['550e8400-e29b-41d4-a716-446655440000'];

        yield 'a numeric string is not an id' => ['42'];

        yield 'zero' => [0];

        yield 'a negative id' => [-3];
    }

    #[Test]
    public function anUnknownUserIsUnrecoverable(): void
    {
        $this->assertGoesToTheFailureTransport(99);
    }

    #[Test]
    public function runsAsTheStampedUserAndRestores(): void
    {
        $wiring = new BusWiring();

        $wiring->task()($wiring->argument(new Envelope(new ConformanceCommand('mine'), [new UserContextStamp(42)])));

        self::assertSame(['mine'], ConformanceCommandHandler::$handled);
        self::assertSame([42, 5], $GLOBALS['__wp_test_set_user'], 'set to 42 before the handler, back to 5 after');
        self::assertSame(5, wp_get_current_user()->ID);
    }

    #[Test]
    public function aLimitThatWordPressCannotRebuildIsRefused(): void
    {
        $wiring = new BusWiring();

        $wiring->task()($wiring->argument(new Envelope(new ConformanceCommand('never'), [new UserContextStamp(42, new Impersonation(7, ['course' => 3]))])));

        self::assertSame([], ConformanceCommandHandler::$handled);
        self::assertCount(1, $wiring->failure->getSent());
        self::assertArrayNotHasKey('__wp_test_set_user', $GLOBALS);
    }

    #[Test]
    public function aPersonWhoActedAsAnotherWithNoLimitRunsAsTheOther(): void
    {
        $wiring = new BusWiring();

        $wiring->task()($wiring->argument(new Envelope(new ConformanceCommand('theirs'), [new UserContextStamp(42, new Impersonation(7, []))])));

        self::assertSame(['theirs'], ConformanceCommandHandler::$handled);
        self::assertSame([42, 5], $GLOBALS['__wp_test_set_user']);
    }

    #[Test]
    public function aMessageWithoutAUserRunsWithNoUser(): void
    {
        $wiring = new BusWiring();

        $wiring->task()($wiring->argument(new Envelope(new ConformanceCommand('anonymous'))));

        self::assertSame([0, 5], $GLOBALS['__wp_test_set_user']);
    }

    #[Test]
    public function aMessageDispatchedInlineIsLeftAlone(): void
    {
        $wiring = new BusWiring();

        $wiring->bus->dispatch(new Envelope(new ConformanceCommand('inline'), [new UserContextStamp('not-a-wp-user')]));

        self::assertSame(['inline'], ConformanceCommandHandler::$handled, 'only a received message is checked');
        self::assertArrayNotHasKey('__wp_test_set_user', $GLOBALS);
    }

    private function assertGoesToTheFailureTransport(int|string $user): void
    {
        $wiring = new BusWiring();

        $wiring->task()($wiring->argument(new Envelope(new ConformanceCommand('never'), [new UserContextStamp($user)])));

        self::assertSame([], ConformanceCommandHandler::$handled, 'no handler runs for a user WordPress does not have');
        $failed = $wiring->failure->getSent();
        self::assertCount(1, $failed);
        self::assertSame(UnrecoverableMessageHandlingException::class, $failed[0]->last(ErrorDetailsStamp::class)?->getExceptionClass());
        self::assertSame($user, $failed[0]->last(UserContextStamp::class)?->getUserId(), 'the stamp reaches the failure transport unchanged, with its type');
        self::assertSame([], $wiring->hostQueue->getSent(), 'an unrecoverable user is never retried');
        self::assertArrayNotHasKey('__wp_test_set_user', $GLOBALS, 'the current user was never switched: ');
    }
}
