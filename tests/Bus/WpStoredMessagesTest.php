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

use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Privacy\Conformance\PersonalDataPlaceConformanceTestCase;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\Framework\Privacy\StoredMessage;
use Middag\Framework\Privacy\StoredMessagesPlace;
use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Bus\WpStoredMessages;
use Middag\WordPress\Exception\WpTransportException;
use Middag\WordPress\Support\ActionSchedulerSupport;
use Middag\WordPress\Tests\Bus\Fixture\SqliteWpdb;
use Middag\WordPress\Tests\Integration\Bus\Fixture\GradeCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Messenger\Envelope;

/**
 * The kit of the framework and the three stores of messages, without a
 * WordPress. The same store runs on a real one in `tests/Integration/Bus`.
 *
 * In its own process: Action Scheduler is there only for these tests.
 *
 * @internal
 */
#[CoversClass(WpStoredMessages::class)]
#[CoversClass(ActionSchedulerSupport::class)]
#[PreserveGlobalState(false)]
#[RunTestsInSeparateProcesses]
final class WpStoredMessagesTest extends PersonalDataPlaceConformanceTestCase
{
    private SqliteWpdb $db;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../stubs/action-scheduler-store-stub.php';
        $GLOBALS['wpdb'] = $this->db = new SqliteWpdb();
        $GLOBALS['__wp_test_cron'] = [];
        $this->db->add('wp_actionscheduler_groups', ['group_id' => 1, 'slug' => 'acme']);
        $this->db->add('wp_actionscheduler_groups', ['group_id' => 2, 'slug' => 'another']);
    }

    #[Test]
    public function whatEndedIsErasedAndWhatWillRunStays(): void
    {
        $states = ['pending' => 'queued', 'in-progress' => 'queued', 'middaglib-redeliver' => 'queued', 'complete' => 'done', 'canceled' => 'done', 'failed' => 'queued'];
        $ids = [];

        foreach (array_keys($states) as $status) {
            $ids[$status] = $this->action($status);
        }

        $anotherPlugin = $this->action('failed', group: 2);

        self::assertSame(array_values($states), array_column($this->export(), 'state'));
        $erasure = $this->createPlace()->erase(5);
        self::assertSame([2, ['queued' => 4]], [$erasure->erased, $erasure->kept]);
        self::assertSame([$ids['pending'], $ids['in-progress'], $ids['middaglib-redeliver'], $ids['failed'], $anotherPlugin], $this->db->ids('wp_actionscheduler_actions', 'action_id'));
        $deleted = array_filter($GLOBALS['__wp_test_dispatched'] ?? [], static fn (array $call): bool => $call['hook'] === 'action_scheduler_deleted_action');
        self::assertSame([[$ids['complete']], [$ids['canceled']]], array_column($deleted, 'args'), 'its logger removes the log of each one');
    }

    #[Test]
    public function aLongArgumentAndTheTimeOfTheLastTryAreRead(): void
    {
        $this->db->add('wp_actionscheduler_actions', ['hook' => WpMessengerHooks::hookFor('acme'), 'group_id' => 1, 'status' => 'failed', 'args' => 'a-hash', 'extended_args' => json_encode([$this->argument('x')]), 'last_attempt_gmt' => '2026-03-04 05:06:07']);

        self::assertSame(['2026-03-04T05:06:07+00:00', 'x'], [$this->export()[0]['since'], $this->export()[0]['fields']['grade']]);
    }

    #[Test]
    public function anEventAndItsLeaseAreOneMessageAndStay(): void
    {
        $hook = WpMessengerHooks::hookFor('acme');
        wp_schedule_single_event(100, $hook, [['id' => 'b', 'redelivery' => 0] + $this->argument('A')]);
        wp_schedule_single_event(200, $hook, [['id' => 'b', 'redelivery' => 1] + $this->argument('A')]);
        wp_schedule_single_event(50, $hook, [['id' => 'a'] + $this->argument('B')]);
        wp_schedule_single_event(50, 'other_hook', [['id' => 'z'] + $this->argument('C')]);

        self::assertSame(['event-a', 'event-b'], array_column($this->export(), 'id'));
        self::assertSame(['queued' => 2], $this->createPlace()->erase(5)->kept);
        self::assertSame(['event-b'], $this->idsAfter('event-a'));
    }

    #[Test]
    public function aFailureThatARetryHoldsStays(): void
    {
        $free = $this->failure('A');
        $held = $this->failure('B', time() + 60);
        $messages = [...$this->messagesOfThePlugin()->messages()];

        self::assertSame(['failed', 'retrying'], array_column($this->export(), 'state'));
        self::assertFalse($messages[1]->remove());
        $erasure = $this->createPlace()->erase(5);
        self::assertSame([1, ['retrying' => 1]], [$erasure->erased, $erasure->kept]);
        self::assertSame([$held], $this->db->ids('wp_acme_messenger_failures'));
        self::assertNull($messages[0]->remove(), 'gone: ' . $free);
    }

    #[Test]
    public function anActionThatRunsAgainOrIsGoneIsNotCounted(): void
    {
        $this->action('canceled');
        $this->action('complete');
        [$again, $gone] = [...$this->messagesOfThePlugin()->messages()];
        $this->db->query("UPDATE wp_actionscheduler_actions SET status = 'failed' WHERE action_id = 1");
        $this->db->query('DELETE FROM wp_actionscheduler_actions WHERE action_id = 2');

        self::assertSame([false, null], [$again->remove(), $gone->remove()]);
    }

    #[Test]
    public function theReadingGoesOnAfterAnyMessageAndThroughThePages(): void
    {
        for ($i = 0; $i < 101; ++$i) {
            $this->action('failed');
            $this->failure('F');
        }

        $all = $this->idsAfter(null);
        self::assertCount(202, $all);
        self::assertSame(array_slice($all, 50), $this->idsAfter($all[49]));
        self::assertSame(array_slice($all, 150), $this->idsAfter($all[149]));
    }

    #[Test]
    public function aHeaderThatIsNotTextIsLeftOutAndTheMessageIsRead(): void
    {
        $argument = $this->argument('A');
        $argument['headers'] += ['X-Number' => 7, 'X-List' => ['a'], 'X-None' => null];
        $this->db->add('wp_actionscheduler_actions', ['hook' => WpMessengerHooks::hookFor('acme'), 'group_id' => 1, 'status' => 'complete', 'args' => json_encode([$argument])]);
        // A list has no name of a header, so nothing says which message it is.
        $this->db->add('wp_acme_messenger_failures', ['body' => $argument['body'], 'headers' => json_encode(array_values($argument['headers']))]);

        self::assertSame(['A'], array_column(array_column($this->export(), 'fields'), 'grade'));
        self::assertSame(1, $this->createPlace()->erase(5)->erased);
    }

    #[Test]
    public function whatCannotBeOpenedIsInNoAnswerAndStays(): void
    {
        $this->db->add('wp_acme_messenger_failures', ['body' => 'not json', 'headers' => '{"type":"Gone"}']);
        $this->db->add('wp_acme_messenger_failures', ['body' => '{}', 'headers' => 'null']);
        $this->db->add('wp_actionscheduler_actions', ['hook' => WpMessengerHooks::hookFor('acme'), 'group_id' => 1, 'status' => 'failed', 'args' => 'broken']);

        self::assertSame([null, null, null], array_map(static fn (StoredMessage $message): ?Envelope => $message->envelope, [...$this->messagesOfThePlugin()->messages()]));
        self::assertTrue($this->createPlace()->erase(5)->nothingToErase());
        self::assertCount(2, $this->db->ids('wp_acme_messenger_failures'));
    }

    #[Test]
    public function aMessageThatThePersonOnlySentStaysWithoutItsFields(): void
    {
        $this->failure('of-another', 0, new UserContextStamp(8));
        $item = [...$this->createPlace()->export(8)][0];

        self::assertSame('only_sent', $item['kept_after_erasure']);
        self::assertStringNotContainsString('of-another', (string) json_encode($item));
        self::assertSame(['only_sent' => 1], $this->createPlace()->erase(8)->kept);
    }

    #[Test]
    public function aTableThatDoesNotAnswerIsNotNoMessage(): void
    {
        $this->action('failed');
        $this->failure('A');
        [$action, $failure] = [...$this->messagesOfThePlugin()->messages()];
        $refused = 0;

        foreach (['wp_acme_messenger_failures' => $failure, 'wp_actionscheduler_actions' => $action] as $table => $message) {
            $this->db->query('DROP TABLE ' . $table);

            foreach ([$message->remove(...), fn (): array => $this->export()] as $call) {
                try {
                    $call();
                } catch (WpTransportException) {
                    ++$refused;
                }
            }
        }

        self::assertSame(4, $refused);
    }

    #[Test]
    public function aPluginWithNoFailureTableHasOnlyTheQueue(): void
    {
        $this->action('failed');
        $this->failure('A');

        self::assertCount(1, [...(new WpStoredMessages('acme', null, new CommandSerializer()))->messages()]);
    }

    protected function createPlace(): PersonalDataPlaceInterface
    {
        return new StoredMessagesPlace($this->messagesOfThePlugin());
    }

    protected function person(): int
    {
        return 5;
    }

    protected function anotherPerson(): int
    {
        return 6;
    }

    protected function personWithNoData(): int
    {
        return 7;
    }

    protected function store(int|string $person): string
    {
        $grade = 'grade ' . bin2hex(random_bytes(6));
        $this->failure($grade, 0, new UserContextStamp(99), (int) $person);

        return $grade;
    }

    private function messagesOfThePlugin(): WpStoredMessages
    {
        return new WpStoredMessages('acme', 'acme_messenger_failures', new CommandSerializer());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function export(): array
    {
        return [...$this->createPlace()->export(5)];
    }

    /**
     * @return list<string>
     */
    private function idsAfter(?string $id): array
    {
        return array_map(static fn (StoredMessage $message): string => $message->id, [...$this->messagesOfThePlugin()->messages($id)]);
    }

    /**
     * @return array{body: string, headers: array<string, string>}
     */
    private function argument(string $grade, ?UserContextStamp $sender = null, int $student = 5): array
    {
        return (new CommandSerializer())->encode(new Envelope(new GradeCommand($student, $grade), $sender instanceof UserContextStamp ? [$sender] : []));
    }

    private function action(string $status, int $group = 1): int
    {
        return $this->db->add('wp_actionscheduler_actions', ['hook' => WpMessengerHooks::hookFor('acme'), 'group_id' => $group, 'status' => $status, 'args' => json_encode([$this->argument('A')])]);
    }

    private function failure(string $grade, int $claimedUntil = 0, ?UserContextStamp $sender = null, int $student = 5): int
    {
        $encoded = $this->argument($grade, $sender, $student);

        return $this->db->add('wp_acme_messenger_failures', ['body' => $encoded['body'], 'headers' => json_encode($encoded['headers']), 'claimed_until' => $claimedUntil]);
    }
}
