<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\DatabaseRows\App;

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;

/** What a service of a plugin receives. */
final readonly class Services
{
    public function __construct(public ConnectionAdapterInterface $connection) {}
}
