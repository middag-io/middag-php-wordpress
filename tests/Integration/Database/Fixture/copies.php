<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\WordPress\Tests\Integration\Database\Fixture\RenamedCopies;
use Psr\Log\AbstractLogger;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\HttpClientInterface;

// php copies.php <directory of the copies> <case> <first plugin> <second plugin>:
// one request of a real WordPress with two plugins that carry their own copy of
// the library. It prints what happened, as JSON. The rows are read on a second
// connection.

require dirname(__DIR__, 4) . '/vendor/autoload.php';

[, $directory, $case, $first, $second] = $argv;
RenamedCopies::load($directory);
$_SERVER += ['HTTP_HOST' => 'localhost', 'SERVER_NAME' => 'localhost', 'SERVER_PROTOCOL' => 'HTTP/1.1', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/'];
define('WP_USE_THEMES', false);
// A public address, as the client refuses any other. The proxy answers for it.
$partner = '93.184.215.14';
define('WP_ACCESSIBLE_HOSTS', $partner);

require rtrim((string) getenv('WORDPRESS_DIR'), '/') . '/wp-load.php';

global $wpdb;

$wpdb->suppress_errors(true);
$table = $wpdb->prefix . 'copies_rows';
$reader = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$reader->query("DROP TABLE IF EXISTS {$table}");
$reader->query("CREATE TABLE {$table} (label VARCHAR(40) NOT NULL) ENGINE=InnoDB");
$rows = static fn (): array => $reader->get_col("SELECT label FROM {$table} ORDER BY label");
$seen = ['log' => [], 'ran' => []];

$plugin = static function (string $copy, string $name) use ($wpdb, &$seen): object {
    $database = $copy . '\Middag\WordPress\Database\\';
    $adapter = new ($database . 'WpdbConnectionAdapter')($wpdb, new ($database . 'WpTableNames')($wpdb, $name . '_'), null, $name);
    $logger = new class($seen['log']) extends AbstractLogger {
        public function __construct(private array &$lines) {}

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->lines[] = (string) $message;
        }
    };

    return (object) ['db' => $adapter, 'work' => new ($database . 'WpTransactionManager')($adapter, $logger)];
};
$try = static function (callable $work): string {
    try {
        $work();

        return 'done';
    } catch (Throwable $throwable) {
        return $throwable->getMessage();
    }
};
$write = static fn (object $plugin, string $label): int => $plugin->db->execute("INSERT INTO {$table} (label) VALUES (:label)", ['label' => $label]);
$later = static function (object $plugin, string $label) use (&$seen): void {
    $plugin->work->afterCommit(static function () use ($label, &$seen): void {
        $seen['ran'][] = $label;
    });
};
$kernel = static function (string $copy, string $name): string {
    $class = $copy . '\Middag\WordPress\Tests\Integration\Database\Fixture\\' . $name . 'TransactionKernel';
    $class::init();

    return $class;
};
// Every other way of the library to change a table, in the copy of a plugin.
$changes = static function (string $copy) use ($wpdb): array {
    $database = $copy . '\Middag\WordPress\Database\\';
    $builder = new (sprintf('%s\Middag\Framework\Database\Schema\SchemaBuilder', $copy))();
    $schema = new ($database . 'Schema\WpDbDeltaSchemaBuilderAdapter')($wpdb, new ($database . 'WpTableNames')($wpdb, 'copies_'), $builder);
    $options = new (sprintf('%s\Middag\WordPress\Runtime\WpPluginOptions', $copy))('/p/copies/copies.php', 'copies', 'copies_', 1);
    $upgrader = sprintf('%sSchema\WpSchemaUpgrader', $database);
    $uninstaller = sprintf('%s\Middag\WordPress\Bus\WpMessengerUninstaller', $copy);

    return [
        'createTable()' => static fn () => $schema->createTable(['name' => 'made', 'columns' => [['name' => 'id', 'type' => 'bigint', 'sequence' => true]]]),
        'dropColumn()' => static fn () => $schema->dropColumn('rows', 'label'),
        'dropTable()' => static fn () => $schema->dropTable('rows'),
        'the upgrade' => static fn () => $upgrader::forPlugin($options, [])->run(),
        'the uninstall of the messages' => static fn () => $uninstaller::uninstall('copies', 'copies_messenger_failures', 'copies_'),
    ];
};

$cases = [
    'nothing open' => static function () use ($first, $second, $plugin, $try, $write, $later, $rows, $table, &$seen): void {
        $a = $plugin($first, 'first');
        $b = $plugin($second, 'second');
        $seen['first'] = $try(static fn () => $a->work->executeAtomic(static fn (): int => $write($a, 'first')));
        $seen['second'] = $try(static fn () => $b->work->executeAtomic(static fn (): int => $write($b, 'second')));
        $seen['write'] = $try(static fn (): int => $write($b, 'plain'));
        $seen['ddl'] = $try(static fn () => $b->db->execute("ALTER TABLE {$table} ADD extra INT NULL"));
        $later($b, 'second');
        $seen['rows'] = $rows();
    },
    'one inside the other' => static function () use ($first, $second, $plugin, $changes, $try, $write, $later, $rows, $table, &$seen): void {
        $a = $plugin($first, 'first');
        $b = $plugin($second, 'second');
        $inside = static function () use ($a, $b, $second, $changes, $try, $write, $later, $rows, $table, &$seen): void {
            $write($a, 'first');
            $later($a, 'first');
            $later($b, 'second');
            $seen['second'] = $try(static fn () => $b->work->executeAtomic(static fn (): int => $write($b, 'second')));
            $seen['write'] = $try(static fn (): int => $write($b, 'plain'));

            // A copy that does not know the state of the other has no way to refuse it.
            if (getenv('WITH_DDL') === '1') {
                $seen['ddl'] = $try(static fn () => $b->db->execute("ALTER TABLE {$table} ADD extra INT NULL"));

                foreach ($changes($second) as $name => $change) {
                    $seen['changes'][$name] = $try($change);
                }
            }

            $seen['meanwhile'] = $rows();
        };
        $seen['first'] = $try(static fn () => $a->work->executeAtomic($inside));
        $seen['rows'] = $rows();
    },
    'the outer one fails' => static function () use ($first, $second, $plugin, $try, $write, $later, $rows, &$seen): void {
        $a = $plugin($first, 'first');
        $b = $plugin($second, 'second');
        $seen['first'] = $try(static fn () => $a->work->executeAtomic(static function () use ($a, $b, $try, $write, $later): never {
            $write($a, 'first');
            $try(static fn () => $b->work->executeAtomic(static fn (): int => $write($b, 'second')));
            $try(static fn (): int => $write($b, 'plain'));
            $later($a, 'first');
            $later($b, 'second');

            throw new RuntimeException('outer');
        }));
        $seen['rows'] = $rows();
    },
    'the inner one fails and it is caught' => static function () use ($first, $second, $plugin, $try, $write, $later, $rows, &$seen): void {
        $a = $plugin($first, 'first');
        $b = $plugin($second, 'second');
        $inside = static function () use ($a, $b, $try, $write, $later, &$seen): void {
            $write($a, 'first');
            $later($a, 'first');
            $seen['second'] = $try(static fn () => $b->work->executeAtomic(static function () use ($b, $write, $later): never {
                $write($b, 'second');
                $later($b, 'second');

                throw new RuntimeException('inner');
            }));
            $write($a, 'first after');
        };
        $seen['first'] = $try(static fn () => $a->work->executeAtomic($inside));
        $seen['rows'] = $rows();
    },
    // The plugins whole, with their containers: a real e-mail and a real call.
    'what leaves' => static function () use ($first, $second, $partner, $kernel, $try, $wpdb, &$seen): void {
        add_action('phpmailer_init', static function (object $mailer): void {
            $mailer->isSMTP();
            $mailer->Host = '127.0.0.1';
            $mailer->Port = (int) getenv('SMTP_PORT');
            $mailer->SMTPAutoTLS = false;
        });
        // Only HTTPS to a public address leaves: the server of the test is the proxy of the site.
        define('WP_PROXY_HOST', getenv('PROXY_HOST'));
        define('WP_PROXY_PORT', getenv('PROXY_PORT'));
        add_filter('https_ssl_verify', '__return_false');
        $late = getenv('LATE') === '1';
        $a = $kernel($first, 'Acme');
        $b = $late ? null : $kernel($second, 'Other');
        $leaves = static function (string $kernel, string $when) use ($partner, $try, &$seen): void {
            $seen['mail ' . $when] = $try(static fn () => $kernel::get(TransportInterface::class)->send((new Email())->from('shop@example.com')->to('ada@example.com')->subject($when)->text('Hi')));
            $seen['call ' . $when] = $try(static fn () => $kernel::get(HttpClientInterface::class)->request('GET', sprintf('https://%s/%s', $partner, rawurlencode($when)))->getContent());
        };
        $manager = static fn (string $kernel): object => $kernel::get(sprintf('%s\Middag\Framework\Database\Contract\TransactionManagerInterface', strstr($kernel, '\\', true)));
        $manager($a)->executeAtomic(static function () use ($a, &$b, $second, $kernel, $leaves, $manager): void {
            $b ??= $kernel($second, 'Other');
            $leaves($a, 'first inside its own');
            $leaves($b, 'second inside the other');
            $manager($b)->executeAtomic(static fn () => $leaves($b, 'second inside both'));
            $leaves($b, 'second after its own');
            $manager($b)->afterCommit(static fn () => $leaves($b, 'second in afterCommit'));
        });
        $leaves($b, 'second at the end');

        foreach ($wpdb->middaglib_after_commit_queues as $queue) {
            $seen['open'][] = $queue->isOpen();
        }
    },
    // Each copy keeps a value of its cache out of the transaction of the other.
    'the cache' => static function () use ($first, $second, $plugin, $try, $wpdb, &$seen): void {
        $a = $plugin($first, 'first');
        $plugin($second, 'second');

        foreach (['commit', 'rollback', 'unknown'] as $end) {
            $inside = static function () use ($second, $end, $wpdb, &$seen): void {
                $queue = $wpdb->middaglib_after_commit_queues[sprintf('%s\Middag\Framework\Database\AfterCommitQueue', $second)];
                $queue->addFirst(static function () use ($end, &$seen): void {
                    $seen['cleared'][] = $end;
                });

                if ($end === 'rollback') {
                    throw new RuntimeException('undone');
                }

                if ($end === 'unknown') {
                    $wpdb->query('COMMIT');
                }
            };
            $try(static fn () => $a->work->executeAtomic($inside));
        }
    },
];
$cases[$case]();
$reader->query("DROP TABLE IF EXISTS {$table}");
$reader->close();
echo "\n", json_encode($seen, JSON_THROW_ON_ERROR), "\n";
