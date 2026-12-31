<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Database;

use Middag\Framework\Exception\MiddagDuplicateRecordException;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Exception\WordPressDatabaseException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * A write that repeats a key, for a `$wpdb` drop-in that keeps no mysqli
 * handle: the error is read from the message of the server.
 *
 * @internal
 */
final class WpdbDuplicateRecordTest extends TestCase
{
    private const string DUPLICATE = "Duplicate entry 'ada@example.org' for key 'wp_people.email'";

    #[Test]
    public function aRepeatedKeyHasItsOwnErrorWithNoValueInTheMessage(): void
    {
        foreach (['insert', 'execute'] as $method) {
            try {
                $this->write(self::DUPLICATE, $method);
                self::fail('The failure was not reported.');
            } catch (MiddagDuplicateRecordException $duplicate) {
                self::assertStringNotContainsString('ada', $duplicate->getMessage());
                self::assertInstanceOf(WordPressDatabaseException::class, $duplicate->getPrevious());
                self::assertSame(1062, $duplicate->getPrevious()->getCode());
                $said = (string) $duplicate->getPrevious()->getPrevious()?->getMessage();
                self::assertSame("Duplicate entry for key 'wp_people.email'", $said, 'the name of the key stays, the value does not');
            }
        }
    }

    #[Test]
    public function anotherFailureIsNotADuplicate(): void
    {
        try {
            $this->write("Unknown column 'nope' in 'field list'", 'insert');
            self::fail('The failure was not reported.');
        } catch (MiddagPersistenceException $failure) {
            self::assertInstanceOf(WordPressDatabaseException::class, $failure);
        }
    }

    private function write(string $error, string $method): void
    {
        $wpdb = new class($error) extends wpdb {
            public function __construct(private readonly string $error) {}

            public function query(string $query): bool|int
            {
                if ($this->answers($query, $answer)) {
                    return $answer;
                }

                $this->last_error = $this->error;

                return false;
            }

            public function insert(string $table, array $data, mixed $format = null): false|int
            {
                $this->last_error = $this->error;

                return false;
            }
        };
        $adapter = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, ''));

        'insert' === $method ? $adapter->insert('people', ['email' => 'ada@example.org']) : $adapter->execute('INSERT INTO wp_people (email) VALUES (?)', ['ada@example.org']);
    }
}
