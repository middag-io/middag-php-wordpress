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

use Middag\Framework\Database\AfterCommitQueue;
use Middag\WordPress\Logging\LoggerWithoutContainer;

/**
 * Keeps the framework's list of this copy at the depth of the connection,
 * whichever plugin opens or ends a boundary: {@see WpdbConnectionAdapter} leaves
 * {@see follow()} in the shared state, and every copy calls the ones of all.
 *
 * @internal
 */
final class AfterCommitListener
{
    /** How many boundaries are open in the list. */
    private int $open = 0;

    /** Whether the outermost one is inside a transaction of other code. */
    private bool $joined = false;

    public function __construct(private readonly AfterCommitQueue $queue, private readonly LateClearings $late) {}

    /**
     * @param string $word  `open`, `join` (an outermost one inside a transaction of other code), `commit`, `rollback`, `unknown`, or `over` (no transaction of other code is open); any other is `unknown`, with a line in the log
     * @param int    $depth the depth that results
     */
    public function follow(string $word, int $depth): void
    {
        if ($word === 'over') {
            $this->late->run();

            return;
        }

        if (!\in_array($word, ['open', 'join', 'commit', 'rollback', 'unknown'], true)) {
            LoggerWithoutContainer::create()->error('Another copy of the library told of a transaction with the word "{word}", which this one does not know: no work of that part runs.', ['word' => $word]);
        }

        // What is open past the step that the word tells lost its own end.
        $this->closeUnknown(match ($word) {
            'open', 'join' => $depth - 1,
            'commit', 'rollback' => $depth + 1,
            default => $depth,
        });

        if ($this->open > $depth) {
            $this->keepForLater();
            --$this->open;
            $word === 'commit' ? $this->queue->commit() : $this->queue->rollback();
        }

        if ($this->open === 0) {
            $this->joined = $word === 'join';
        }

        while ($this->open < $depth) {
            ++$this->open;
            $this->queue->open();
        }
    }

    /**
     * Before the end of the outermost one. What a failure undid is in it too.
     */
    private function keepForLater(): void
    {
        if ($this->joined && $this->open === 1) {
            $this->late->keep($this->queue->clearings());
        }
    }

    private function closeUnknown(int $keep): void
    {
        while ($this->open > max(0, $keep)) {
            $this->keepForLater();
            --$this->open;
            $this->queue->endUnknown();
        }
    }
}
