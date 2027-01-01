<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Integration;

use Middag\WordPress\Tests\Cases\Host\Plugin;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

/** @internal */
final class IntegrationCasesTest extends WordPressTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        mkdir("{$this->folder}/src");
        array_map(fn (string $file): bool => copy($file, "{$this->folder}/src/" . basename($file)), glob(__DIR__ . '/App/src/*.php') ?: []);
    }

    protected static function set(): string
    {
        return 'integration';
    }

    protected static function known(): array
    {
        return [];
    }

    protected static function more(array $options): Plugin
    {
        return new Plugin('', capabilities: ['orders.read' => 'proof_orders_read']);
    }

    protected function adapter(array $suite, array $case, string $path): IntegrationAdapter
    {
        return new IntegrationAdapter($this->folder);
    }
}
