<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Bus;

use ActionScheduler_Logger;
use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\Framework\Privacy\PlaceErasure;
use Middag\Framework\Privacy\StoredMessage;
use Middag\Framework\Privacy\StoredMessagesPlace;
use Middag\WordPress\Bus\WpActionSchedulerTransport;
use Middag\WordPress\Bus\WpFailureTransport;
use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Bus\WpRedelivery;
use Middag\WordPress\Bus\WpStoredMessages;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use Middag\WordPress\Tests\Integration\Bus\Fixture\GradeCommand;
use Middag\WordPress\Tests\Integration\Bus\Fixture\QueueFixtureKernel;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Messenger\Envelope;

/**
 * The messages of a plugin in the queue of WordPress and in the failure table, as
 * its place of personal data and the privacy tool of WordPress see them.
 *
 * @internal
 */
final class WpStoredMessagesTest extends MessengerIntegrationTestCase
{
    private const int STUDENT = 900_007;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPlugin();
    }

    #[Test]
    public function anActionThatWillRunIsKeptAndTheCopyOfOneThatRanIsErasedWithItsLog(): void
    {
        global $wpdb;

        $this->send(new GradeCommand(self::STUDENT, str_repeat('long ', 100)));
        [$waiting] = self::actions();
        $this->send(new GradeCommand(self::STUDENT, 'short'));
        $ran = max(self::actions());
        $wpdb->update($wpdb->actionscheduler_actions, ['status' => 'complete'], ['action_id' => $ran]);
        self::assertNotSame([], ActionScheduler_Logger::instance()->get_logs((string) $ran));

        self::assertSame(['action-' . $waiting => 'queued', 'action-' . $ran => 'done'], array_column($this->export(self::STUDENT), 'state', 'id'));
        self::assertSame(str_repeat('long ', 100), $this->export(self::STUDENT)[0]['fields']['grade']);
        $erasure = $this->erase(self::STUDENT);

        self::assertSame([1, ['queued' => 1]], [$erasure->erased, $erasure->kept]);
        self::assertSame([$waiting], self::actions());
        self::assertSame([], self::actions('complete'));
        self::assertSame([], ActionScheduler_Logger::instance()->get_logs((string) $ran));
    }

    #[Test]
    public function aLostDeliveryStillRunsAfterAnErasureAndItsOldActionIsErasedLater(): void
    {
        global $wpdb;

        $this->send(new GradeCommand(self::STUDENT, 'A'));
        [$lost] = self::actions();
        $wpdb->update($wpdb->actionscheduler_actions, ['status' => 'failed'], ['action_id' => $lost]);

        $before = $this->erase(self::STUDENT);
        self::assertSame([0, ['queued' => 1]], [$before->erased, $before->kept]);
        self::assertSame(1, (new WpRedelivery(self::GROUP, new RecordingLogger()))->reconcile(), 'the work was not lost');

        $after = $this->erase(self::STUDENT);
        self::assertSame([1, ['queued' => 1]], [$after->erased, $after->kept], 'the old action goes, and its copy will run');
        self::assertCount(1, self::actions());
        self::assertSame([], self::actions('canceled'));
    }

    #[Test]
    public function aMessageOnWpCronIsOneItemWithItsLease(): void
    {
        (new WpActionSchedulerTransport('async', WpMessengerHooks::hookFor(self::GROUP), self::GROUP, new CommandSerializer(), false))->send(new Envelope(new GradeCommand(self::STUDENT, 'A')));
        self::assertCount(2, self::cronEvents(WpMessengerHooks::hookFor(self::GROUP)));

        self::assertCount(1, $this->export(self::STUDENT));
        self::assertSame(['queued' => 1], $this->erase(self::STUDENT)->kept);
    }

    #[Test]
    public function aFailureThatARetryHoldsIsKept(): void
    {
        $failures = $this->failures();
        $failures->send(new Envelope(new GradeCommand(self::STUDENT, 'A')));
        self::assertCount(1, $failures->get());

        self::assertSame(['retrying' => 1], $this->erase(self::STUDENT)->kept);
        self::assertSame(1, $failures->getMessageCount());

        unset($failures);
        self::assertSame(1, $this->erase(self::STUDENT)->erased);
    }

    #[Test]
    public function theReadingGoesOnAfterAnyMessage(): void
    {
        $this->send(new GradeCommand(self::STUDENT, 'A'));
        $this->send(new GradeCommand(self::STUDENT, 'B'));
        $cron = new WpActionSchedulerTransport('async', WpMessengerHooks::hookFor(self::GROUP), self::GROUP, new CommandSerializer(), false);
        $cron->send(new Envelope(new GradeCommand(self::STUDENT, 'C')));
        $cron->send(new Envelope(new GradeCommand(self::STUDENT, 'D')));
        $this->failures()->send(new Envelope(new GradeCommand(self::STUDENT, 'E')));
        $this->failures()->send(new Envelope(new GradeCommand(self::STUDENT, 'F')));
        $store = new WpStoredMessages(self::GROUP, QueueFixtureKernel::FAILURE_TABLE, new CommandSerializer());
        $ids = array_map(static fn (StoredMessage $message): string => $message->id, iterator_to_array($store->messages(), false));

        self::assertSame(['action', 'action', 'event', 'event', 'failed', 'failed'], array_map(static fn (string $id): string => strstr($id, '-', true) ?: '', $ids));

        foreach ($ids as $index => $id) {
            self::assertSame(\array_slice($ids, $index + 1), array_map(static fn (StoredMessage $message): string => $message->id, iterator_to_array($store->messages($id), false)));
        }
    }

    #[Test]
    public function whatSomebodyRemovedMeanwhileIsNeitherErasedNorKept(): void
    {
        global $wpdb;

        $this->send(new GradeCommand(self::STUDENT, 'A'));
        $wpdb->update($wpdb->actionscheduler_actions, ['status' => 'complete'], ['action_id' => self::actions()[0]]);
        $this->failures()->send(new Envelope(new GradeCommand(self::STUDENT, 'B')));
        $messages = iterator_to_array((new WpStoredMessages(self::GROUP, QueueFixtureKernel::FAILURE_TABLE, new CommandSerializer()))->messages(), false);
        self::assertCount(2, $messages);
        self::assertSame(2, $this->erase(self::STUDENT)->erased);

        self::assertSame([null, null], array_map(static fn (StoredMessage $message): ?bool => $message->remove(), $messages));
    }

    #[Test]
    public function whatCannotBeOpenedStopsNothing(): void
    {
        $this->failures()->keepUndecodable('not json', ['type' => 'Gone'], 'async', 'gone');
        $this->failures()->send(new Envelope(new GradeCommand(self::STUDENT, 'A')));

        self::assertCount(1, $this->export(self::STUDENT));
        self::assertSame(1, $this->erase(self::STUDENT)->erased);
        self::assertSame(1, $this->failures()->getMessageCount());
    }

    #[Test]
    public function theToolOfWordPressSaysWhatStaysAndWhy(): void
    {
        $teacher = (int) wp_insert_user(['user_login' => 'grade-teacher', 'user_pass' => wp_generate_password(), 'user_email' => 'teacher@example.org']);
        wp_set_current_user(1);

        try {
            $this->failures()->send(new Envelope(new GradeCommand(self::STUDENT, 'grade-of-the-student'), [new UserContextStamp($teacher)]));
            $key = self::GROUP . ':' . StoredMessagesPlace::name();

            $export = apply_filters('wp_privacy_personal_data_exporters', [])[$key]['callback']('teacher@example.org', 1);
            self::assertStringContainsString('you only sent it', (string) json_encode($export));
            self::assertStringNotContainsString('grade-of-the-student', (string) json_encode($export));

            $answer = apply_filters('wp_privacy_personal_data_erasers', [])[$key]['callback']('teacher@example.org', 1);
            self::assertSame([false, true], [$answer['items_removed'], $answer['items_retained']]);
            self::assertStringContainsString('the person only sent these messages', $answer['messages'][0]);
            self::assertSame(1, $this->failures()->getMessageCount());
        } finally {
            require_once ABSPATH . 'wp-admin/includes/user.php';
            wp_delete_user($teacher);
        }
    }

    private function send(GradeCommand $command): void
    {
        (new WpActionSchedulerTransport('async', WpMessengerHooks::hookFor(self::GROUP), self::GROUP, new CommandSerializer()))->send(new Envelope($command));
    }

    private function failures(): WpFailureTransport
    {
        return new WpFailureTransport($GLOBALS['wpdb'], QueueFixtureKernel::FAILURE_TABLE, new CommandSerializer(), new RecordingLogger());
    }

    private function place(): StoredMessagesPlace
    {
        return new StoredMessagesPlace(new WpStoredMessages(self::GROUP, QueueFixtureKernel::FAILURE_TABLE, new CommandSerializer()));
    }

    private function erase(int $person): PlaceErasure
    {
        return $this->place()->erase($person);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function export(int $person): array
    {
        return iterator_to_array($this->place()->export($person), false);
    }
}
