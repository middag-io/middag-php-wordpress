<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\InternalEvents\App\src;

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/** Gives the test what any service of the application receives. */
#[AsCommand('services')]
final class Services extends Command
{
    public static ?self $received = null;

    public function __construct(
        public readonly EventDispatcherInterface $events,
        public readonly TransactionManagerInterface $transactions,
        public readonly HookManagerInterface $hooks,
        public readonly MessageBusInterface $bus,
        public readonly ConnectionAdapterInterface $connection,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        self::$received = $this;

        return Command::SUCCESS;
    }
}
