<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Files;

use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

// Here, and not in the adapter: PHP chooses the function in the first call.
require_once __DIR__ . '/store-faults.php';

require_once __DIR__ . '/link-fault.php';

/** @internal */
final class FilesCasesTest extends WordPressTestCase
{
    protected static function set(): string
    {
        return 'files';
    }

    protected static function known(): array
    {
        return self::ofTheFramework('f02', 'f23') + [
            'f37' => new Known(Outcome::Missing, 'The store refuses, and nothing is written. In WordPress the plugin cannot accept this risk: the store takes the acceptance only for a disk with no hard links.', [3 => ['written'], 4 => ['body']]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): FilesAdapter
    {
        return new FilesAdapter($suite, $this->folder);
    }
}
