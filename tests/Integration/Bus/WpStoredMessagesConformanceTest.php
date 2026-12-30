<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Bus;

use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Privacy\Conformance\PersonalDataPlaceConformanceTestCase;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\Framework\Privacy\StoredMessagesPlace;
use Middag\WordPress\Bus\WpFailureTable;
use Middag\WordPress\Bus\WpFailureTransport;
use Middag\WordPress\Bus\WpStoredMessages;
use Middag\WordPress\Tests\Bus\Fixture\RecordingLogger;
use Middag\WordPress\Tests\Integration\Bus\Fixture\GradeCommand;
use Symfony\Component\Messenger\Envelope;

/**
 * The personal data kit of the framework over the failure table, on a real database.
 *
 * @internal
 */
final class WpStoredMessagesConformanceTest extends PersonalDataPlaceConformanceTestCase
{
    private const string TABLE = 'personal_messenger_failures';

    protected function setUp(): void
    {
        $this->drop();

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta(WpFailureTable::createSql($GLOBALS['wpdb'], self::TABLE));
    }

    protected function tearDown(): void
    {
        $this->drop();
    }

    protected function createPlace(): PersonalDataPlaceInterface
    {
        return new StoredMessagesPlace(new WpStoredMessages('personal', self::TABLE, new CommandSerializer()));
    }

    protected function person(): int
    {
        return 900_007;
    }

    protected function anotherPerson(): int
    {
        return 900_008;
    }

    protected function personWithNoData(): int
    {
        return 900_009;
    }

    protected function store(int|string $person): string
    {
        $grade = 'grade ' . bin2hex(random_bytes(6));
        (new WpFailureTransport($GLOBALS['wpdb'], self::TABLE, new CommandSerializer(), new RecordingLogger()))->send(new Envelope(new GradeCommand((int) $person, $grade)));

        return $grade;
    }

    private function drop(): void
    {
        $GLOBALS['wpdb']->query('DROP TABLE IF EXISTS ' . $GLOBALS['wpdb']->prefix . self::TABLE);
    }
}
