<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Customer;

use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

/** @internal */
final class CustomerCasesTest extends WordPressTestCase
{
    protected static function set(): string
    {
        return 'customer';
    }

    protected static function known(): array
    {
        return [];
    }

    protected function adapter(array $suite, array $case, string $path): CustomerAdapter
    {
        return new CustomerAdapter($suite, $this->folder);
    }
}
