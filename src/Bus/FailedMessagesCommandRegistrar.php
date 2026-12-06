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
use Symfony\Component\Console\Output\ConsoleOutput;
use WP_CLI;

/**
 * Registers `<root> failed show|retry|remove` with WP-CLI (WP-010, rule 20),
 * a system callback of an operator shell that calls
 * {@see FailedMessagesConsole::run()}. Outside WP-CLI, {@see register()} does
 * nothing and returns false.
 *
 * @api
 */
final readonly class FailedMessagesCommandRegistrar
{
    public const string SUBCOMMAND = 'failed';

    /**
     * @throws InvalidArgumentException when the root is not a single WP-CLI word
     */
    public function __construct(
        private FailedMessagesConsole $console,
        private string $root,
    ) {
        if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $root) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid WP-CLI command root "%s": use lowercase letters, digits and dashes.', $root));
        }
    }

    public function commandName(): string
    {
        return $this->root . ' ' . self::SUBCOMMAND;
    }

    public function register(): bool
    {
        if (!\defined('WP_CLI') || \constant('WP_CLI') !== true || !class_exists(WP_CLI::class)) {
            return false;
        }

        WP_CLI::add_command($this->commandName(), function (array $args): void {
            $code = $this->console->run(array_values(array_map(strval(...), $args)), new ConsoleOutput());

            if ($code !== 0) {
                WP_CLI::halt($code);
            }
        }, [
            'shortdesc' => 'Show, retry or remove the failed messages of the product.',
        ]);

        return true;
    }
}
