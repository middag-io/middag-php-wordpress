<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Bus;

use InvalidArgumentException;
use Middag\Framework\Bus\Console\RunRecurringCommand;
use Middag\Framework\Logging\Console\DebugLogCommand;
use Symfony\Component\Console\Output\ConsoleOutput;
use WP_CLI;

/**
 * Registers `<root> failed show|retry|remove`, `<root> recurring run` and
 * `<root> log debug` with WP-CLI (WP-010, rule 20), system callbacks of an operator shell that call
 * {@see MessengerConsole::run()} with the positional arguments and the
 * options WP-CLI parsed (`--force`, `--transport=<name>`). Outside WP-CLI,
 * {@see register()} does nothing and returns false.
 *
 * @api
 */
final readonly class MessengerCommandRegistrar
{
    public const string FAILED = 'failed';

    public const string RECURRING_RUN = 'recurring run';

    /** The detailed log of one part, for up to 60 minutes. */
    public const string LOG_DEBUG = 'log debug';

    /**
     * @throws InvalidArgumentException when the root is not a single WP-CLI word
     */
    public function __construct(
        private MessengerConsole $console,
        private string $root,
    ) {
        if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $root) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid WP-CLI command root "%s": use lowercase letters, digits and dashes.', $root));
        }
    }

    /**
     * @return list<string> the WP-CLI commands {@see register()} adds
     */
    public function commandNames(): array
    {
        return [$this->root . ' ' . self::FAILED, $this->root . ' ' . self::RECURRING_RUN, $this->root . ' ' . self::LOG_DEBUG];
    }

    public function register(): bool
    {
        if (!\defined('WP_CLI') || \constant('WP_CLI') !== true || !class_exists(WP_CLI::class)) {
            return false;
        }

        WP_CLI::add_command($this->root . ' ' . self::FAILED, function (array $args, array $options = []): void {
            $this->call($args, $options);
        }, [
            'shortdesc' => 'Show, retry or remove the failed messages of the plugin.',
        ]);

        WP_CLI::add_command($this->root . ' ' . self::RECURRING_RUN, function (array $args, array $options = []): void {
            $this->call([RunRecurringCommand::NAME, ...$args], $options);
        }, [
            'shortdesc' => 'Run a recurring command of the plugin now, with no current user.',
        ]);

        WP_CLI::add_command($this->root . ' ' . self::LOG_DEBUG, function (array $args, array $options = []): void {
            $this->call([DebugLogCommand::NAME, ...$args], $options);
        }, [
            'shortdesc' => 'Turn on the detailed log of one part of the plugin, for up to 60 minutes: <part> --minutes=30, or --off.',
        ]);

        return true;
    }

    /**
     * The console arguments of a WP-CLI call: the positional arguments, then
     * each option as `--name` or `--name=value`.
     *
     * @param array<mixed> $args
     * @param array<mixed> $options
     *
     * @return list<string>
     */
    public static function argv(array $args, array $options): array
    {
        $argv = array_values(array_map(static fn (mixed $arg): string => \is_scalar($arg) ? (string) $arg : '', $args));

        foreach ($options as $name => $value) {
            if ($value === false || !\is_scalar($value)) {
                continue;
            }

            $argv[] = $value === true ? '--' . $name : '--' . $name . '=' . $value;
        }

        return $argv;
    }

    /**
     * @param array<mixed> $args
     * @param array<mixed> $options
     */
    private function call(array $args, array $options): void
    {
        $code = $this->console->run(self::argv($args, $options), new ConsoleOutput());

        if ($code !== 0) {
            WP_CLI::halt($code);
        }
    }
}
