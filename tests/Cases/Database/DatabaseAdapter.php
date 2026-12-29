<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Database;

use InvalidArgumentException;
use LogicException;
use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Middag\Framework\Database\OutsideInTransactionException;
use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\Framework\Exception\MiddagDuplicateRecordException;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\Framework\Persistence\Query\QueryBuilder;
use Middag\Framework\Tests\Cases\Database\Refusal;
use Middag\WordPress\Database\Schema\WpDbDeltaSchemaBuilderAdapter;
use Middag\WordPress\Database\Schema\WpMigrationRunner;
use Middag\WordPress\Database\Schema\WpSchemaUpgrader;
use Middag\WordPress\Database\Schema\WpSchemaUpgradeRunningException;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Persistence\VersionTracker;
use Middag\WordPress\Tests\Cases\Database\App\Services;
use Middag\WordPress\Tests\Cases\Host\CaseKernel;
use Middag\WordPress\Tests\Cases\Host\Plugin;
use Middag\WordPress\Tests\Cases\Host\Site;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Runs the steps of a case on the connection that a service of the plugin
 * receives, over `$wpdb`, and the migrations with {@see WpSchemaUpgrader}.
 */
final class DatabaseAdapter
{
    public const string APPLICATION = 'application';

    public const string CONNECTION = 'connection';

    private readonly ConnectionAdapterInterface $connection;

    private readonly TransactionManagerInterface $transactions;

    private readonly MailerInterface $mailer;

    private readonly VersionTracker $version;

    private readonly WpTableNames $tables;

    /** Whether the library called the code of the plugin. */
    private bool $ran = false;

    /** @var list<string> the calls to other systems that happened in this write */
    private array $called = [];

    /**
     * @param array<string, mixed> $suite
     * @param array<string, mixed> $case
     */
    public function __construct(private readonly array $suite, array $case, string $folder)
    {
        Site::start(new Plugin($folder, code: ['Middag\WordPress\Tests\Cases\Database\App\\' => __DIR__ . '/App'], entries: [Services::class]));
        add_filter('pre_wp_mail', '__return_true');
        $services = CaseKernel::get(Services::class);
        $this->connection = $services->connection;
        $this->transactions = $services->transactions;
        $this->mailer = $services->mailer;
        $this->version = $services->version;
        $this->tables = $services->tables;

        if (!($case['empty'] ?? false)) {
            $this->migrate(['files' => ['0001_base']]);
        }
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function write(array $step): array
    {
        $this->called = [];

        try {
            $this->connection->transaction(function (ConnectionAdapterInterface $connection) use ($step): void {
                // What goes outside waits for the commit, by the operation of the library.
                foreach ($step['then'] ?? [] as $name) {
                    $this->transactions->afterCommit(fn () => $this->callOutside($name));
                }

                $this->steps($connection, $step['steps']);
            });
        } catch (Throwable $throwable) {
            return ['result' => 'undone', 'called' => $this->called] + self::code($throwable);
        }

        return ['result' => 'done', 'called' => $this->called];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function get(array $step): array
    {
        return $this->connection->find($step['table'], ['id' => $step['id']]) ?? ['missing' => true];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function migrate(array $step): array
    {
        $migrations = [];

        foreach ($step['files'] as $file) {
            $migrations[(int) $file] = $this->suite['migrations'][$file]['steps'];
        }

        // The order of the code is of the plugin. The library says if anything runs.
        ksort($migrations);
        $builder = new SchemaBuilder();

        foreach (self::columnsAfter($migrations) as $name => $columns) {
            $builder->register(['name' => $name, 'keys' => [['type' => 'primary', 'fields' => ['id']]], 'columns' => [
                ['name' => 'id', 'type' => 'varchar', 'length' => 64, 'notnull' => true],
                ...array_map(static fn (string $column): array => ['name' => $column, 'type' => 'varchar', 'length' => 255], $columns),
            ]]);
        }

        $error = null;
        $before = $this->inPlace($step['files']);
        $this->ran = false;

        try {
            $this->upgrader($builder, $migrations, $step['dies_after'] ?? null)->run();
        } catch (WpSchemaUpgradeRunningException) {
            $error = WpSchemaUpgradeRunningException::CODE;
        } catch (Refusal $refusal) {
            $error = $refusal->getMessage();
        }

        $applied = array_values(array_diff($this->inPlace($step['files']), $before));
        sort($applied);

        // With everything in place, the library does not call the code of the plugin again.
        return ['error' => $error, 'applied' => $applied === [] && $error === null && $this->ran ? ['nothing new, and it ran'] : $applied];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function version(array $step): array
    {
        foreach (array_keys($this->suite['migrations']) as $file) {
            if ((int) $file === $this->version->getVersion()) {
                return ['version' => $file];
            }
        }

        return ['version' => null];
    }

    /**
     * The steps of a version as a plugin writes them: the step that moves data is in
     * `beforeSchemaUpgrade()`, and has to be able to run again.
     *
     * @param array<int, list<array<string, mixed>>> $migrations
     */
    private function upgrader(SchemaBuilder $builder, array $migrations, ?int $diesAfter): WpSchemaUpgrader
    {
        $adapter = new WpDbDeltaSchemaBuilderAdapter(Site::database(), $this->tables, $builder);
        // The plugin looks at the version that is installed, and runs what came after it.
        $installed = $this->version->getVersion();
        $steps = array_merge(...array_filter($migrations, static fn (int $version): bool => $version > $installed, ARRAY_FILTER_USE_KEY));

        return new WpSchemaUpgrader(WpMigrationRunner::make($builder, $adapter, $this->version), max(array_keys($migrations)), wpdb: Site::database(), beforeUpgrade: function () use ($steps, $adapter, $diesAfter): void {
            $this->ran = true;

            foreach ($steps as $index => $step) {
                if ($diesAfter !== null && $index >= $diesAfter) {
                    throw new Refusal('died');
                }

                $table = $this->connection->dialect()->table($step['table']);

                match ($step['do']) {
                    'add_column' => $adapter->columnExists($step['table'], $step['column']) || $this->connection->execute("ALTER TABLE {$table} ADD {$step['column']} VARCHAR(255)"),
                    'copy' => $this->connection->execute("UPDATE {$table} SET {$step['to']} = {$step['from']} WHERE {$step['to']} IS NULL"),
                    default => null,
                };
            }
        });
    }

    /** @param list<array<string, mixed>> $steps */
    private function steps(ConnectionAdapterInterface $connection, array $steps): void
    {
        foreach ($steps as $step) {
            match ($step['do']) {
                'inner' => $this->inner($connection, $step),
                'insert' => $this->insert($connection, $step),
                'change' => $this->change($connection, $step),
                'remove' => $this->remove($connection, $step),
                'remove_all' => (new QueryBuilder($step['table'], $connection))->deleteAll(),
                'fail' => throw new Refusal($step['code']),
                'outside' => $this->callOutside($step['name']),
                // By the side of the library, as when the server does it.
                'ended_by_database' => Site::database()->query('ROLLBACK'),
            };
        }
    }

    /** @param array<string, mixed> $step */
    private function inner(ConnectionAdapterInterface $connection, array $step): void
    {
        try {
            $connection->transaction(fn (ConnectionAdapterInterface $inner) => $this->steps($inner, $step['steps']));
        } catch (Throwable $throwable) {
            if (!($step['caught'] ?? false)) {
                throw $throwable;
            }
        }
    }

    /** @param array<string, mixed> $step */
    private function insert(ConnectionAdapterInterface $connection, array $step): void
    {
        $row = ['id' => $step['id']] + $step['set'];

        if ($step['if_absent'] ?? false) {
            (new QueryBuilder($step['table'], $connection))->upsert([$row], 'id', []);
        } else {
            $connection->insert($step['table'], $row);
        }
    }

    /** @param array<string, mixed> $step */
    private function change(ConnectionAdapterInterface $connection, array $step): void
    {
        $query = (new QueryBuilder($step['table'], $connection))->where('id', $step['id']);

        foreach ($step['where'] ?? [] as $column => $value) {
            $query->where($column, $value);
        }

        $changed = $query->update($step['set']);

        // The library says how many. To compare is of the product, and so is the code.
        if (isset($step['rows']) && $changed !== $step['rows']) {
            throw new Refusal($step['code'] ?? 'no code');
        }
    }

    /**
     * The two operations of the library that remove. One that accepts is enough to fail.
     *
     * @param array<string, mixed> $step
     */
    private function remove(ConnectionAdapterInterface $connection, array $step): void
    {
        $query = new QueryBuilder($step['table'], $connection);

        foreach ($step['where'] as $column => $value) {
            $query->where($column, $value);
        }

        try {
            $query->delete();
        } catch (LogicException) {
            $connection->delete($step['table'], $step['where']);
        }
    }

    private function callOutside(string $name): void
    {
        $this->mailer->send((new Email())->from('from@school.example')->to('to@school.example')->text($name));
        $this->called[] = $this->inATransaction() ? "{$name}, before the commit" : $name;
    }

    /** By the side of the library: a savepoint lasts to the next command only inside a transaction. */
    private function inATransaction(): bool
    {
        $database = Site::database();
        $quiet = $database->suppress_errors();

        try {
            $database->query('SAVEPOINT proof_probe');

            return $database->query('ROLLBACK TO SAVEPOINT proof_probe') !== false;
        } finally {
            $database->suppress_errors($quiet);
        }
    }

    /**
     * Which files are in the database: its tables and columns are there, and the library says that version or a later one.
     *
     * @param list<string> $files
     *
     * @return list<string>
     */
    private function inPlace(array $files): array
    {
        $adapter = new WpDbDeltaSchemaBuilderAdapter(Site::database(), $this->tables, new SchemaBuilder());

        return array_values(array_filter($files, function (string $file) use ($adapter): bool {
            foreach (self::columnsAfter([$this->suite['migrations'][$file]['steps']]) as $table => $columns) {
                if (array_filter($columns, static fn (string $column): bool => !$adapter->columnExists($table, $column)) !== []) {
                    return false;
                }
            }

            return $this->version->getVersion() >= (int) $file;
        }));
    }

    /**
     * @param array<int, list<array<string, mixed>>> $migrations
     *
     * @return array<string, list<string>>
     */
    private static function columnsAfter(array $migrations): array
    {
        $tables = [];

        foreach (array_merge(...$migrations) as $step) {
            $tables[$step['table']] = [...$tables[$step['table']] ?? [], ...match ($step['do']) {
                'add_table' => $step['columns'],
                'add_column' => [$step['column']],
                default => [],
            }];
        }

        return $tables;
    }

    /**
     * The library says the kind of error with a class, and these are the codes of the cases.
     *
     * @return array{code: string, text?: null|string}
     */
    private static function code(Throwable $throwable): array
    {
        $message = $throwable->getMessage();
        // The text of the database comes after this, in the message of the library.
        $text = preg_match('/^wpdb .* failed: ./', $message) === 1 ? $message : null;

        return match (true) {
            $throwable instanceof Refusal => ['code' => $message],
            $throwable instanceof InvalidArgumentException => ['code' => 'name_invalid'],
            $throwable instanceof OutsideInTransactionException => ['code' => 'outside_in_transaction'],
            $throwable instanceof MiddagDuplicateRecordException => ['code' => 'repeated', 'text' => $text],
            !$throwable instanceof MiddagPersistenceException => ['code' => $throwable::class, 'text' => $message],
            str_contains($message, 'empty conditions would delete every row') || str_contains($message, 'refusing to delete all rows') => ['code' => 'condition_required'],
            str_contains($message, 'he transaction was ended by the server') => ['code' => 'transaction_ended'],
            default => ['code' => 'database_error', 'text' => $text],
        };
    }
}
