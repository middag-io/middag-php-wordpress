<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Cache;

use ArgumentCountError;
use Closure;
use Error;
use Fiber;
use InvalidArgumentException;
use LogicException;
use Middag\Framework\Cache\AreaCache;
use Middag\Framework\Cache\CacheArea;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\Cache\App\src\CaseClock;
use Middag\Framework\Tests\Cases\Cache\App\src\Services;
use Middag\Framework\Tests\Cases\Cache\App\src\Store;
use Middag\Framework\Tests\Cases\Cache\SourceDown;
use Middag\Framework\Tests\Cases\RunningApplication;
use ReflectionClass;
use Symfony\Component\Cache\Adapter\AbstractAdapter;
use Symfony\Component\Cache\LockRegistry;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use WP_Object_Cache;
use wpdb;

/**
 * Reads and writes as a service of a plugin does: the source is
 * a table, and the cache is the {@see AreaCache} that it
 * receives. A transaction that stays open is another application, with its own
 * connection, over the same cache server.
 *
 * A list goes by the contract of Symfony, that the library also gives, because
 * an area has no group.
 */
final class CacheAdapter
{
    private const string OUTSIDE = '';

    /** @var array<string, Services> */
    private array $services = [];

    /** @var array<string, RunningApplication> alive as long as its services are used */
    private array $applications = [];

    /** @var array<string, Fiber<mixed, mixed, mixed, mixed>> the transactions that are open */
    private array $open = [];

    /** @var array<string, array{Fiber<mixed, mixed, mixed, mixed>}> the readings that did not end */
    private array $slow = [];

    private int $format = 1;

    private bool $sourceIsUp = true;

    private int $sourceReads = 0;

    private readonly wpdb $direct;

    private readonly Entries $entries;

    /** @var array<string, wpdb> the connection of each one */
    private array $requests = [];

    /**
     * @param array<string, mixed> $suite
     * @param array<string, mixed> $case
     */
    public function __construct(private readonly array $suite, array $case, private readonly string $folder, bool $server)
    {
        $text = (string) json_encode($case['steps']);
        CaseClock::$now = CaseClock::START;
        // What another case said about the server that was off, in the temporary folder of this process (Host/bootstrap.php).
        array_map(unlink(...), glob(sys_get_temp_dir() . '/cache-pause-*') ?: []);
        Store::reset(str_contains($text, '"area":"list"'));
        $this->entries = new Entries($server);
        wp_using_ext_object_cache($server);
        $this->direct = self::connection();
        $this->direct->query('DROP TABLE IF EXISTS source');
        $this->direct->query('CREATE TABLE source (area VARCHAR(20), id VARCHAR(20), customer VARCHAR(20), content TEXT, PRIMARY KEY (area, id, customer))');
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function write(array $step): array
    {
        $rows = 0;
        $this->in($step, function (Services $services) use ($step, &$rows): void {
            $rows = $services->connection->execute('REPLACE INTO source (area, id, customer, content) VALUES (?, ?, ?, ?)', $this->row($step));

            if (($step['dies'] ?? null) === 'before_clear') {
                return;
            }

            $languages = is_array($step['value']) && ($this->suite['areas'][$step['area']]['vary'] ?? false) ? array_keys($step['value']) : [null];

            foreach ($languages as $language) {
                $services->areas->forget($this->area($step['area']), self::id($step['id'], $language), $step['customer'] ?? null);
            }

            if ($services->pool instanceof TagAwareCacheInterface) {
                $services->pool->invalidateTags([self::group($step['area'], $step['customer'] ?? null)]);
            }
        });

        // Who died after the commit left the row, and cleared nothing.
        return [isset($step['dies']) ? 'died' : 'written' => $rows > 0];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function read(array $step): array
    {
        $before = $this->sourceReads;

        try {
            $value = $this->in($step, fn (Services $services): mixed => $this->remember($services, $step));
        } catch (SourceDown) {
            return ['error' => 'source_down'];
        } catch (InvalidArgumentException $exception) {
            return ['error' => str_contains($exception->getMessage(), 'belongs to a customer') ? 'customer_required' : $exception->getMessage()];
        }

        return ['value' => $value, 'from' => $this->sourceReads > $before ? 'source' : 'cache', 'kept' => $this->entries->with(":{$step['area']}.") !== []];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function clear(array $step): array
    {
        return ['cleared' => $this->in($step, static fn (Services $services): bool => $services->pool->clear())];
    }

    /**
     * Another application, in the same folder of the cache.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function neighbour(array $step): array
    {
        return $this->in($step, function () use ($step): array {
            if ($step['put'] ?? false) {
                $this->entries->server ? wp_cache_set('theirs', 'theirs', 'another') : set_transient('another_theirs', 'theirs', 3600);
            }

            return ['present' => ($this->entries->server ? wp_cache_get('theirs', 'another') : get_transient('another_theirs')) === 'theirs'];
        });
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function behind_our_back(array $step): array
    {
        $this->direct->query($this->direct->prepare('REPLACE INTO source (area, id, customer, content) VALUES (%s, %s, %s, %s)', $this->row($step)));

        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function wait(array $step): array
    {
        CaseClock::$now += $step['seconds'];
        $this->entries->wait($step['seconds']);

        return [];
    }

    /**
     * What the case does not say is not said to the library either.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function declare(array $step): array
    {
        $said = ['name' => $step['area'], 'accepts' => is_string(...)] + (isset($step['seconds']) ? ['seconds' => $step['seconds']] : []);

        try {
            match ($step['scope'] ?? null) {
                'customer' => CacheArea::ofCustomer(...$said),
                'shared' => CacheArea::shared(...$said),
                null => (new ReflectionClass(CacheArea::class))->getConstructor()?->isPublic() ? null : throw new Error('scope'),
            };
        } catch (ArgumentCountError $error) {
            return ['error' => str_contains($error->getMessage(), '($seconds) not passed') ? 'period_required' : $error->getMessage()];
        } catch (Error) {
            // Only the two names, ofCustomer() and shared(), make an area.
            return ['error' => 'scope_required'];
        }

        return ['error' => null];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function begin(array $step): array
    {
        $services = $this->services($step['by']);
        $this->request($step['by']);
        $fiber = new Fiber(static function () use ($services): void {
            $services->connection->transaction(static function (): void {
                for ($work = Fiber::suspend(); $work instanceof Closure; $work = Fiber::suspend($work()));

                if ($work === 'rollback') {
                    throw new LogicException('rollback');
                }
            });
        });
        $fiber->start();
        $this->open[$step['by']] = $fiber;

        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function commit(array $step): array
    {
        $this->request($step['by']);
        $this->open[$step['by']]->resume('commit');
        unset($this->open[$step['by']]);

        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function rollback(array $step): array
    {
        $this->request($step['by']);

        try {
            $this->open[$step['by']]->resume('rollback');
        } catch (LogicException) {
            unset($this->open[$step['by']]);
        }

        return [];
    }

    /**
     * It read the source, and did not store yet.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function slow_read(array $step): array
    {
        $slow = $this->services('slow');
        $this->request('slow');
        $fiber = new Fiber(fn (): mixed => $this->remember($slow, $step, Fiber::suspend(...)));
        $fiber->start();
        $this->slow[$step['as_']] = [$fiber];

        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function arrives(array $step): array
    {
        [$fiber] = $this->slow[$step['as_']];
        $this->request('slow');
        $fiber->resume();

        return ['value' => $fiber->getReturn()];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function spoil(array $step): array
    {
        $names = array_keys($this->entries->with(":{$step['area']}.")) ?: throw new LogicException('There is no entry to spoil.');

        foreach ($names as $name) {
            $this->entries->spoil($name, $step['raw']);
        }

        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function deploy(array $step): array
    {
        $this->format = $step['format'];

        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function cache_server(array $step): array
    {
        [Store::$up, Store::$full] = [$step['up'], $step['full'] ?? false];

        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function source_server(array $step): array
    {
        $this->sourceIsUp = $step['up'];

        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function many(array $step): array
    {
        Store::$waited = 0;
        $answers = 0;

        for ($time = 0; $time < $step['times']; ++$time) {
            $answers += isset($this->read($step)['value']) ? 1 : 0;
        }

        return ['answers' => $answers, 'waited_for_cache' => Store::$waited];
    }

    /**
     * Entries that are made at the same moment, and when WordPress ends each one. The
     * options table has the hour of the end, so what it took to make them is counted.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function spread(array $step): array
    {
        $services = $this->services(self::OUTSIDE);
        $this->request(self::OUTSIDE);
        $area = $this->area($step['area']);
        $period = $this->suite['areas'][$step['area']]['seconds'];
        $began = time();

        for ($entry = 0; $entry < $step['entries']; ++$entry) {
            $services->areas->remember($area, "e{$entry}", static fn (): string => 'made', 'a');
        }

        $seconds = $this->entries->with(":{$step['area']}.");
        $took = $this->entries->server ? 0 : time() - $began + 1;

        if (count($seconds) !== $step['entries'] || min($seconds) < $period * (1 - $this->suite['spread']) - $took) {
            throw new LogicException('An entry is not there, or ends sooner than the cases say: ' . json_encode($seconds));
        }

        return [
            'ends_together' => max($seconds) - min($seconds) <= $took,
            'over_the_period' => count(array_filter($seconds, static fn (int $kept): bool => $kept === 0 || $kept > $period)),
        ];
    }

    /**
     * Processes that start together. Symfony turns the wait off in a command
     * line, so it is turned on as in a web server.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function crowd(array $step): array
    {
        $content = $this->source($this->services(self::OUTSIDE), $step);
        $start = microtime(true) + 3;
        $people = [];

        for ($person = 0; $person < $step['people']; ++$person) {
            $process = pcntl_fork();

            if ($process === 0) {
                // Another request of the site: its connection, its start of the plugin.
                $services = $this->services("person-{$person}");
                $this->request("person-{$person}");
                if ($services->store instanceof AbstractAdapter) {
                    $services->store->setCallbackWrapper(LockRegistry::compute(...));
                }
                time_sleep_until($start);
                $value = $services->areas->remember($this->area($step['area']), $step['id'], function () use ($content): mixed {
                    file_put_contents("{$this->folder}/reads", '.', FILE_APPEND | LOCK_EX);
                    usleep(300_000);

                    return $content;
                }, $step['customer']);
                file_put_contents("{$this->folder}/answers", $value === $content ? '.' : '', FILE_APPEND | LOCK_EX);
                // Nothing of the test runs again in the end of the child.
                posix_kill((int) getmypid(), SIGKILL);
            }

            $people[] = $process;
        }

        foreach ($people as $process) {
            pcntl_waitpid($process, $status);
        }

        return ['answers' => (int) @filesize("{$this->folder}/answers"), 'source_reads' => (int) @filesize("{$this->folder}/reads")];
    }

    /** @param array<string, mixed> $step */
    private function remember(Services $services, array $step, ?callable $afterTheSource = null): mixed
    {
        $load = function () use ($services, $step, $afterTheSource): mixed {
            ++$this->sourceReads;
            $value = $this->source($services, $step);

            if ($afterTheSource !== null) {
                $afterTheSource();
            }

            return $value;
        };
        $customer = $step['customer'] ?? null;

        if ($step['area'] !== 'list') {
            return $services->areas->remember($this->area($step['area']), self::id($step['id'], $step['vary'] ?? null), $load, $customer);
        }

        $area = $this->suite['areas']['list'];

        return $services->pool instanceof TagAwareCacheInterface
            ? $services->pool->get("list.{$customer}.{$step['id']}", static function (ItemInterface $item) use ($load, $area, $customer): mixed {
                $item->expiresAfter($area['seconds'])->tag(self::group($area['of'], $customer));

                return $load();
            })
            : throw new LogicException('The pool has no groups.');
    }

    /** @param array<string, mixed> $step */
    private function source(Services $services, array $step): mixed
    {
        if (!$this->sourceIsUp) {
            throw new SourceDown();
        }

        if ($step['area'] === 'list') {
            $rows = $services->connection->fetchAll('SELECT content FROM source WHERE area = ? AND customer = ?', ['course', $step['customer']]);
            $values = array_map(static fn (array $row): mixed => json_decode($row['content'], true), $rows);
            sort($values);

            return $values;
        }

        $rows = $services->connection->fetchAll('SELECT content FROM source WHERE area = ? AND id = ? AND customer = ?', [$step['area'], $step['id'], $step['customer'] ?? '']);
        $value = json_decode($rows[0]['content'] ?? 'null', true);

        return isset($step['vary']) ? $value[$step['vary']] ?? null : $value;
    }

    /** What does not exist is kept too, as the areas of the cases say, and so is a secret: it is the library that would not keep it. */
    private function area(string $name): CacheArea
    {
        $area = $this->suite['areas'][$name];
        $accepts = static fn (mixed $value): bool => $value === null || is_string($value) || isset($value['secret']);

        return $area['scope'] === 'shared'
            ? CacheArea::shared($name, $area['seconds'], $accepts, $this->format)
            : CacheArea::ofCustomer($name, $area['seconds'], $accepts, $this->format);
    }

    /** @return list<string>|string */
    private static function id(string $id, ?string $language): array|string
    {
        return $language === null ? $id : [$id, $language];
    }

    private static function group(string $area, ?string $customer): string
    {
        return "group-of-{$area}-{$customer}";
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return list<string>
     */
    private function row(array $step): array
    {
        return [$step['area'], $step['id'], $step['customer'] ?? '', (string) json_encode($step['value'])];
    }

    /**
     * @param array<string, mixed>     $step
     * @param Closure(Services): mixed $work
     */
    private function in(array $step, Closure $work): mixed
    {
        $by = $step['by'] ?? self::OUTSIDE;
        $services = $this->services($by);
        $this->request($by);

        return isset($this->open[$by]) ? $this->open[$by]->resume(static fn (): mixed => $work($services)) : $work($services);
    }

    /** Each step is another request: its connection, and nothing in the memory of WordPress. */
    private function request(string $by): void
    {
        $GLOBALS['wpdb'] = $this->requests[$by];
        $GLOBALS['wp_object_cache'] = $this->entries->server ? new ObjectCache() : new WP_Object_Cache();
    }

    private static function connection(): wpdb
    {
        $connection = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $connection->set_prefix($GLOBALS['table_prefix']);

        return $connection;
    }

    private function services(string $by): Services
    {
        if (isset($this->services[$by])) {
            return $this->services[$by];
        }

        Services::$received = null;
        $GLOBALS['wpdb'] = self::connection();
        $application = Applications::start(
            projectDir: $this->folder,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            rateLimit: null,
        );
        $this->requests[$by] = $GLOBALS['wpdb'];
        $console = $application->console();
        $console->setAutoExit(false);
        $output = new BufferedOutput();
        $console->run(new ArrayInput(['command' => 'services']), $output);
        $this->applications[$by] = $application;

        return $this->services[$by] = Services::$received ?? throw new LogicException('The service received nothing: ' . $output->fetch());
    }
}
