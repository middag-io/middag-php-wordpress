<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\DatabaseRows;

use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

/** @internal */
final class DatabaseRowsCasesTest extends WordPressTestCase
{
    protected static function set(): string
    {
        return 'database-rows';
    }

    protected static function known(): array
    {
        return [];
    }

    protected function adapter(array $suite, array $case, string $path): DatabaseRowsAdapter
    {
        return new DatabaseRowsAdapter($suite, $this->folder);
    }
}
