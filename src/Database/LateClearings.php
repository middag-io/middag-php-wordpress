<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Database;

use Middag\WordPress\Exception\WordPressDatabaseException;
use Middag\WordPress\Logging\LoggerWithoutContainer;
use Middag\WordPress\Support\HookSupport;
use Throwable;
use wpdb;

/**
 * The clearings of the cache done inside a transaction of other code, at the end
 * of a boundary of ours or outside any, which run once more after that
 * transaction: until it commits, another request reads the old value and puts it
 * back in the cache.
 *
 * They run when the server says that no transaction is open, at the next question
 * of the library, or at the end of the request. To clear once too often does no
 * harm. Without such a transaction there is nothing here.
 *
 * @internal
 */
final class LateClearings
{
    /** A process that never sees the end of that transaction does not keep more. */
    public const int MOST = 1000;

    /** @var array<array-key, callable(): void> by what each one clears, so the same one is here once */
    private array $waiting = [];

    private bool $endIsHooked = false;

    public function __construct(private readonly wpdb $wpdb) {}

    /**
     * @param array<array-key, callable(): void> $clearings
     */
    public function keep(array $clearings): void
    {
        if ($clearings === []) {
            return;
        }

        $this->waiting = [...$this->waiting, ...$clearings];

        if (\count($this->waiting) > self::MOST) {
            LoggerWithoutContainer::create()->warning('A transaction of other code stays open, and too many clearings of the cache wait for its end: they run now. The cache may keep a value of before it.');
            $this->run();

            return;
        }

        if (!$this->endIsHooked) {
            $this->endIsHooked = true;
            // The last of the hook: whoever opened the transaction may end it there, and after it the object cache closes.
            HookSupport::addAction('shutdown', $this->runAtTheEnd(...), PHP_INT_MAX);
        }
    }

    public function run(): void
    {
        $waiting = $this->waiting;
        $this->waiting = [];

        foreach ($waiting as $clearing) {
            try {
                $clearing();
            } catch (Throwable $throwable) {
                LoggerWithoutContainer::create()->error('A clearing of the cache failed after the transaction of other code, and the cache may keep a value of before it: {exception}', ['exception' => $throwable]);
            }
        }
    }

    private function runAtTheEnd(): void
    {
        $waiting = $this->waiting;
        $this->run();

        if ($waiting === [] || !$this->mayBeOpen()) {
            return;
        }

        // Still open: a function of the end of the process may commit it. What nobody commits, the server undoes.
        $this->waiting = $waiting;
        register_shutdown_function($this->run(...));
    }

    private function mayBeOpen(): bool
    {
        try {
            return ServerTransaction::isOpen($this->wpdb);
        } catch (WordPressDatabaseException) {
            return true;
        }
    }
}
