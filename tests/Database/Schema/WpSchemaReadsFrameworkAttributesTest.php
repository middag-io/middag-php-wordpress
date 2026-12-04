<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Database\Schema;

use Middag\Framework\Database\Attribute\Table;
use Middag\Framework\Database\Schema\SchemaAttributeReader;
use Middag\Framework\Database\Schema\SchemaBuilder;
use Middag\WordPress\Database\Schema\WpSchemaSqlRenderer;
use Middag\WordPress\Tests\Database\Schema\Fixtures\OwnersSchema;
use Middag\WordPress\Tests\Database\Schema\Fixtures\WidgetsSchema;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

/**
 * @internal
 */
#[CoversClass(WpSchemaSqlRenderer::class)]
final class WpSchemaReadsFrameworkAttributesTest extends TestCase
{
    #[Test]
    public function usesTheFrameworkReaderOnly(): void
    {
        $descriptor = (new SchemaAttributeReader())->read(WidgetsSchema::class);

        // The framework reader gives the descriptor; the SchemaBuilder holds the same one.
        $builder = (new SchemaBuilder())->loadFromClasses([WidgetsSchema::class, OwnersSchema::class]);
        self::assertSame($descriptor, $builder->table('widgets'));
        self::assertSame(['widgets', 'owners'], $builder->tables());

        // The renderer consumes that descriptor as it is.
        $sql = (new WpSchemaSqlRenderer())->render($descriptor, 'wp_widgets', '');
        self::assertStringContainsString('CREATE TABLE wp_widgets', $sql);

        // WordPress adds no attribute of its own: no class of the library under
        // src/Database is an attribute, and none is named like a schema attribute.
        $root = dirname(__DIR__, 3) . '/src';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/Database'));
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());
            self::assertStringNotContainsString('#[Attribute', $source, $file->getPathname());
            self::assertStringNotContainsString('Attribute::TARGET', $source, $file->getPathname());
        }

        self::assertSame(Table::class, (new ReflectionClass(WidgetsSchema::class))->getAttributes()[0]->getName());
    }
}
