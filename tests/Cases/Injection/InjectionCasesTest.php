<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Injection;

use Middag\Framework\Tests\Cases\Injection\InjectionAdapter;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

/** @internal */
final class InjectionCasesTest extends WordPressTestCase
{
    private ?InjectionAdapter $adapter = null;

    protected function tearDown(): void
    {
        $this->adapter?->remove();
        parent::tearDown();
    }

    protected static function set(): string
    {
        return 'injection';
    }

    protected static function known(): array
    {
        return [];
    }

    protected function adapter(array $suite, array $case, string $path): InjectionAdapter
    {
        return $this->adapter = new InjectionAdapter();
    }
}
