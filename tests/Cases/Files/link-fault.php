<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The disk of a case with no hard links.

namespace Middag\WordPress\Runtime;

use Middag\Framework\Tests\Cases\Files\Disk;

function link(string $from, string $to): bool
{
    return !Disk::$hasNoLinks && \link($from, $to);
}
