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

use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

/** @internal */
final class DatabaseCasesTest extends WordPressTestCase
{
    protected static function set(): string
    {
        return 'database';
    }

    protected static function known(): array
    {
        return self::ofTheFramework('d09') + [
            'd06' => new Known(Outcome::Fails, 'Nobody hears "done": who called receives the error, and what came before is undone. The receipt that was written after stays: here a statement sent straight to `$wpdb` ends the transaction, and when the session of the database falls, `$wpdb` connects again and repeats the write outside of the transaction.', [4 => ['missing']]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): DatabaseAdapter
    {
        return new DatabaseAdapter($suite, $case, $this->folder);
    }
}
