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

use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Database\WpTransactionManager;
use Middag\WordPress\Exception\WordPressDatabaseException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use stdClass;
use Stringable;
use wpdb;

/**
 * WP-006 row 21: the work of after the commit, over the shared `$wpdb`.
 *
 * @internal
 */
final class WpAfterCommitTest extends TestCase
{
    private wpdb $wpdb;

    private WpTransactionManager $acme;

    private WpTransactionManager $other;

    /** @var list<string> */
    private array $ran = [];

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        $this->wpdb = new wpdb();
        $this->acme = $this->manager('acme_');
        $this->other = $this->manager('other_');
    }

    #[Test]
    public function outsideATransactionTheWorkRunsNow(): void
    {
        $this->acme->afterCommit($this->work('now'));

        self::assertSame(['now'], $this->ran);
        self::assertSame([], $this->wpdb->sent);
    }

    #[Test]
    public function theWorkRunsInOrderAfterTheOutermostCommitOfAnyPlugin(): void
    {
        $this->acme->executeAtomic(function (): void {
            $this->acme->afterCommit($this->work('first'));
            $this->other->executeAtomic(function (): void {
                $this->other->afterCommit($this->work('inner'));
            });
            $this->acme->afterCommit($this->work('last'));

            self::assertSame([], $this->ran, 'nothing runs before the commit');
        });

        self::assertSame(['first', 'inner', 'last'], $this->ran);
    }

    #[Test]
    public function aRollbackDropsOnlyTheWorkOfThePartItUndoes(): void
    {
        $this->acme->executeAtomic(function (): void {
            $this->acme->afterCommit($this->work('kept'));

            try {
                $this->other->executeAtomic(function (): never {
                    $this->other->afterCommit($this->work('undone'));

                    throw new RuntimeException('inner');
                });
            } catch (RuntimeException) {
                $this->acme->afterCommit($this->work('after the undone part'));
            }
        });

        self::assertSame(['kept', 'after the undone part'], $this->ran);

        $this->ran = [];
        self::assertInstanceOf(RuntimeException::class, $this->acme->executeGraceful(function (): never {
            $this->acme->afterCommit($this->work('undone'));

            throw new RuntimeException('outer');
        }));
        $this->acme->executeAtomic(static fn (): null => null);
        self::assertSame([], $this->ran, 'the next transaction runs nothing of the one before');
        self::assertSame([], $this->logged);
    }

    #[Test]
    public function aWorkThatFailsStopsNoOtherAndUndoesNothing(): void
    {
        $answer = $this->acme->executeGraceful(function (): string {
            $this->acme->afterCommit(static fn (): never => throw new RuntimeException('mail'));
            $this->acme->afterCommit($this->work('second'));

            return 'done';
        });

        self::assertSame('done', $answer);
        self::assertSame(['second'], $this->ran);
        self::assertSame('COMMIT', $this->wpdb->sent[array_key_last($this->wpdb->sent)]);
        self::assertCount(1, $this->logged);
        self::assertStringStartsWith('error', $this->logged[0]);
    }

    #[Test]
    public function whatAWorkAsksForRunsAtTheEndOfTheList(): void
    {
        $this->acme->executeAtomic(function (): void {
            $this->acme->afterCommit(function (): void {
                $this->ran[] = 'first';
                $this->other->executeAtomic(function (): void {
                    $this->other->afterCommit($this->work('of its own transaction'));
                });
                $this->acme->afterCommit($this->work('outside a transaction'));
            });
            $this->acme->afterCommit($this->work('second'));
        });

        self::assertSame(['first', 'second', 'of its own transaction', 'outside a transaction'], $this->ran);
    }

    /**
     * A copy of the package with another format opened the boundary: its end is
     * not seen from here, so the work never runs, not even later.
     */
    #[Test]
    public function insideABoundaryOfAnotherFormatTheWorkNeverRunsAndTheLogSaysIt(): void
    {
        $foreign = new stdClass();
        $foreign->version = 1;
        $foreign->depth = 1;
        $foreign->ended = false;
        $before = clone $foreign;
        $this->wpdb = new wpdb();
        $this->wpdb->middaglib_transaction_state = $foreign;
        $manager = $this->manager('acme_');

        $manager->afterCommit($this->work('no end in sight'));
        self::assertEquals($before, $foreign, 'the state of the other is never written');

        // The other ended: what is asked for now runs now, and the first one still does not.
        $foreign->depth = 0;
        $manager->afterCommit($this->work('nothing open'));

        self::assertSame(['nothing open'], $this->ran);
        self::assertCount(1, $this->logged);
        self::assertStringContainsString('did not run', $this->logged[0]);
    }

    /**
     * The outermost boundary is a savepoint in a transaction that somebody else
     * opened: its commit is not seen.
     */
    #[Test]
    public function inATransactionOfSomebodyElseTheWorkDoesNotRunAndTheLogSaysIt(): void
    {
        $this->acme->executeAtomic(function (): void {
            $state = $this->wpdb->middaglib_transaction_state;
            self::assertInstanceOf(stdClass::class, $state);
            $state->joined = true;
            $this->acme->afterCommit($this->work('no end in sight'));
            $state->joined = false;
        });

        self::assertSame([], $this->ran);
        self::assertCount(1, $this->logged);
    }

    #[Test]
    public function aTransactionTheServerEndedRunsNothingAndTheLogSaysIt(): void
    {
        try {
            $this->acme->executeAtomic(function (): void {
                $this->acme->afterCommit($this->work('lost'));
                $state = $this->wpdb->middaglib_transaction_state;
                self::assertInstanceOf(stdClass::class, $state);
                $state->ended = true;
            });
            self::fail('A transaction the server ended is never reported as committed.');
        } catch (WordPressDatabaseException) {
            $this->addToAssertionCount(1);
        }

        self::assertSame([], $this->ran);
        self::assertCount(1, $this->logged);
    }

    private function work(string $name): callable
    {
        return function () use ($name): void {
            $this->ran[] = $name;
        };
    }

    private function manager(string $prefix): WpTransactionManager
    {
        $logger = new class($this->logged) extends AbstractLogger {
            /**
             * @param list<string> $lines
             */
            public function __construct(private array &$lines) {}

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->lines[] = $level . ' ' . $message;
            }
        };

        return new WpTransactionManager(new WpdbConnectionAdapter($this->wpdb, new WpTableNames($this->wpdb, $prefix)), $logger);
    }
}
