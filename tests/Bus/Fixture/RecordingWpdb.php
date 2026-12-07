<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Bus\Fixture;

use wpdb;

/**
 * A `wpdb` that records its writes and opens no connection, over the stub
 * and over a real WordPress alike.
 *
 * @internal
 */
class RecordingWpdb extends wpdb
{
    /** @var list<array{method: string, args: list<mixed>}> */
    public array $writes = [];

    public function __construct(private readonly bool $refuse = false)
    {
        $this->prefix = 'wp_';
    }

    public function insert($table, $data, $format = null): false|int
    {
        $this->writes[] = ['method' => 'insert', 'args' => [$table, $data, $format]];

        if ($this->refuse) {
            return false;
        }

        ++$this->insert_id;

        return 1;
    }

    public function update($table, $data, $where, $format = null, $where_format = null): false|int
    {
        $this->writes[] = ['method' => 'update', 'args' => [$table, $data, $where, $format, $where_format]];

        return 1;
    }
}
