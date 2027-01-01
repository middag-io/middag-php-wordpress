<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Console;

use LogicException;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Tests\Cases\Console\App\src\Order;
use Middag\Framework\Tests\Cases\Console\App\src\Services;
use Middag\WordPress\Bus\MessengerConsole;
use Middag\WordPress\Tests\Cases\Host\ActionQueue;
use Middag\WordPress\Tests\Cases\Host\CaseKernel;
use Middag\WordPress\Tests\Cases\Host\HostedApplication;
use Middag\WordPress\Tests\Cases\Host\Plugin;
use Middag\WordPress\Tests\Cases\Host\Words;

/**
 * In WordPress the commands are of WP-CLI, and a plugin writes its own there. The
 * library brings some, and answers for how they end: these take the place of the
 * ones of the cases. An order is a message that failed, to count is `show`, to erase
 * is `remove`, and to send is a recurring command that somebody runs by hand.
 *
 * Each one is in a process of its own, with a terminal when the case has a person.
 */
final readonly class ConsoleAdapter
{
    public function __construct(private string $folder)
    {
        new HostedApplication($folder, self::options(), self::plugin());
        // The command of 3 in the morning is run by hand here. Each turn of the runner would schedule it
        // first, and in that minute it would take the turn of an order.
        remove_all_actions('action_scheduler_before_process_queue');

        for ($order = 0; $order < 2; ++$order) {
            CaseKernel::get(Services::class)->bus->dispatch(new Order());
            ActionQueue::work();
        }

        if (count(ActionQueue::failures()) !== 2) {
            throw new LogicException('The two orders are not there.');
        }
    }

    /** @return array<string, mixed> */
    public static function options(): array
    {
        return [
            'environment' => 'prod',
            'transports' => ['orders' => new TransportOptions('doctrine://default'), 'failed' => new TransportOptions('doctrine://default?queue_name=failed')],
            'failureTransport' => 'failed',
        ];
    }

    public static function plugin(): Plugin
    {
        return new Plugin('', entries: [MessengerConsole::class], wire: static function (CaseKernel $kernel): void {
            ActionQueue::listen($kernel, 300);
        });
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function run(array $step): array
    {
        $before = ActionQueue::failures();
        $person = $step['terminal'] ?? false;
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/console.php', $this->folder, ...$this->words($step['args'], $before)],
            [$person ? ['pty'] : ['file', '/dev/null', 'r'], ['file', "{$this->folder}/out", 'w'], ['file', "{$this->folder}/err", 'w']],
            $pipes,
            null,
            ['CASE_DOWN' => $step['down'][0] ?? '', 'COLUMNS' => '200'] + getenv(),
        ) ?: throw new LogicException('The process did not start.');
        // It asks for each one.
        $person && fwrite($pipes[0], str_repeat($step['answer'] . "\n", 2));
        $code = proc_close($process);
        $out = trim((string) file_get_contents("{$this->folder}/out"));
        $err = trim((string) file_get_contents("{$this->folder}/err"));

        return [
            'code' => $code,
            'out' => preg_match('/There are (\d+) messages pending/', $out, $match) === 1 ? "{$match[1]} orders" : $out,
            'err' => $this->told($err),
            'erased' => count($before) - count(ActionQueue::failures()),
            'asked' => preg_match('/^.*\?/m', $out . "\n" . $err, $match) === 1 ? trim($match[0]) : null,
            'shows' => isset($step['look_for']) && str_contains($out . $err, $step['look_for']),
        ];
    }

    /**
     * @param list<string>                $words
     * @param list<array<string, string>> $orders
     *
     * @return list<string>
     */
    private function words(array $words, array $orders): array
    {
        $command = array_shift($words);

        return match (true) {
            $command === 'orders:count' => ['messenger:failed:show', ...$words],
            // What asks for a word that is missing is the other one: with none, `remove` first asks for who confirms.
            $words === [] && $command === 'orders:erase' => ['middag:recurring:run'],
            $command === 'orders:erase' => ['messenger:failed:remove', ...array_column($orders, 'id'), ...str_replace(array_values(Words::OPTIONS), array_keys(Words::OPTIONS), array_slice($words, 1))],
            $command === 'orders:send' => ['middag:recurring:run', 'SendOrders', ...$words],
            default => [$command, ...$words],
        };
    }

    /** What the console told, in the words of the cases. What is not known stays as it is. */
    private function told(string $error): string
    {
        return match (1) {
            preg_match('/^Unknown command: (\S+)\./', $error, $match) => "unknown command: {$match[1]}",
            preg_match('/The "([^"]+)" option does not exist\./', $error, $match) => "unknown option: {$match[1]}",
            preg_match('/Not enough arguments \(missing: "recurring"\)\./', $error) => 'missing: customer',
            preg_match('/Confirm with (--\w+)\./', $error, $match) => 'confirm with ' . Words::of(Words::OPTIONS, $match[1]),
            default => $error,
        };
    }
}
