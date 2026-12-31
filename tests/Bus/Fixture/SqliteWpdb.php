<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Bus\Fixture;

use PDO;
use PDOException;
use wpdb;

/**
 * A `wpdb` over a database in memory, with the tables that the places of
 * personal data read. The same SQL runs on MySQL in the integration tests.
 *
 * @internal
 */
final class SqliteWpdb extends wpdb
{
    public string $usermeta = 'wp_usermeta';

    public string $actionscheduler_actions = 'wp_actionscheduler_actions';

    public string $actionscheduler_groups = 'wp_actionscheduler_groups';

    private readonly PDO $pdo;

    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE wp_usermeta (umeta_id INTEGER PRIMARY KEY, user_id INTEGER, meta_key TEXT, meta_value TEXT)');
        $this->pdo->exec("CREATE TABLE wp_actionscheduler_actions (action_id INTEGER PRIMARY KEY, hook TEXT, status TEXT, args TEXT, extended_args TEXT, group_id INTEGER, scheduled_date_gmt TEXT DEFAULT '2026-01-02 00:00:00', last_attempt_gmt TEXT DEFAULT '0000-00-00 00:00:00')");
        $this->pdo->exec('CREATE TABLE wp_actionscheduler_groups (group_id INTEGER PRIMARY KEY, slug TEXT)');
        $this->pdo->exec("CREATE TABLE wp_acme_messenger_failures (id INTEGER PRIMARY KEY, body TEXT, headers TEXT, created_gmt TEXT DEFAULT '2026-01-01 00:00:00', claimed_until INTEGER DEFAULT 0)");
    }

    /**
     * @param array<string, mixed> $values
     */
    public function add(string $table, array $values): int
    {
        $this->pdo->prepare(sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(', ', array_keys($values)), implode(', ', array_fill(0, count($values), '?'))))->execute(array_values($values));

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return list<int>
     */
    public function ids(string $table, string $id = 'id'): array
    {
        return array_map(intval(...), $this->pdo->query("SELECT {$id} FROM {$table} ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN));
    }

    public function prepare(string $query, mixed ...$args): string
    {
        return (string) preg_replace_callback('/%[ds]/', function (array $found) use (&$args): string {
            $value = array_shift($args);

            return $found[0] === '%d' ? (string) (int) $value : $this->pdo->quote((string) $value);
        }, $query);
    }

    public function get_results(?string $query = null, string $output = 'OBJECT'): array
    {
        // MySQL escapes a LIKE by a backslash and SQLite asks for it.
        return $this->run((string) preg_replace("/LIKE ('[^']*')/", "LIKE $1 ESCAPE '\\'", (string) $query)) ?? [];
    }

    public function get_var(?string $query = null, int $x = 0, int $y = 0): ?string
    {
        $row = $this->run((string) $query)[0] ?? null;

        return $row === null ? null : (string) array_values($row)[0];
    }

    public function query(string $query): bool|int
    {
        if ($this->answers($query, $answer)) {
            return $answer;
        }

        $this->last_error = '';

        try {
            return (int) $this->pdo->exec($query);
        } catch (PDOException $exception) {
            $this->last_error = $exception->getMessage();

            return false;
        }
    }

    /**
     * @return null|list<array<string, mixed>>
     */
    private function run(string $query): ?array
    {
        $this->last_error = '';

        try {
            return $this->pdo->query($query)->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $exception) {
            $this->last_error = $exception->getMessage();

            return null;
        }
    }
}
