<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Architecture;

use Middag\WordPress\Cache\WpObjectCacheAdapter;
use Middag\WordPress\Database\Schema\WpDbDeltaSchemaBuilderAdapter;
use Middag\WordPress\Database\Schema\WpMigrationRunner;
use Middag\WordPress\Database\Schema\WpSchemaSqlRenderer;
use Middag\WordPress\Database\Schema\WpSchemaUpgrader;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpdbSqlDialect;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Database\WpTransactionManager;
use Middag\WordPress\Filesystem\WpPrivateFilesystem;
use Middag\WordPress\Http\Client\WpDestinationGuard;
use Middag\WordPress\Http\Client\WpHttpClientFactory;
use Middag\WordPress\Http\Client\WpHttpOptions;
use Middag\WordPress\Mail\EmailTemplateBuilder;
use Middag\WordPress\Mail\WpMailTransport;
use Middag\WordPress\Persistence\VersionTracker;
use Middag\WordPress\Runtime\WpPrivateDirectory;
use Middag\WordPress\Translation\WpTranslator;
use PhpToken;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

/**
 * WP-012 rule 1: no class of the infrastructure ports holds a static
 * property, reads the process-wide `HostContext` slot or takes the neutral
 * `middaglib` marker as the default of a constructor argument: every plugin
 * value comes by constructor.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoStateInInfrastructureTest extends TestCase
{
    private const array CLASSES = [
        WpMailTransport::class, EmailTemplateBuilder::class,
        WpDestinationGuard::class, WpHttpOptions::class, WpHttpClientFactory::class,
        WpObjectCacheAdapter::class, WpTranslator::class,
        WpTableNames::class, WpdbConnectionAdapter::class, WpdbSqlDialect::class, WpTransactionManager::class,
        WpDbDeltaSchemaBuilderAdapter::class, WpMigrationRunner::class, WpSchemaUpgrader::class, WpSchemaSqlRenderer::class,
        VersionTracker::class, WpPrivateFilesystem::class, WpPrivateDirectory::class,
    ];

    #[Test]
    public function noStaticPropertyAndNoHostContextRead(): void
    {
        $offenders = [];

        foreach (self::CLASSES as $class) {
            $reflection = new ReflectionClass($class);

            foreach ($reflection->getProperties(ReflectionProperty::IS_STATIC) as $property) {
                // A parent of a vendor (Symfony's AbstractAdapter) is not this package's.
                if ($property->getDeclaringClass()->getName() === $class) {
                    $offenders[] = $class . '::$' . $property->getName();
                }
            }

            $source = (string) file_get_contents((string) $reflection->getFileName());
            $code = implode('', array_map(static fn (PhpToken $token): string => $token->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $token->text, PhpToken::tokenize($source)));

            if (str_contains($code, 'HostContext')) {
                $offenders[] = $class . ' reads HostContext';
            }

            // A plugin value never defaults to the neutral marker.
            foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
                if ($parameter->isDefaultValueAvailable() && \is_string($parameter->getDefaultValue()) && str_contains($parameter->getDefaultValue(), 'middaglib')) {
                    $offenders[] = $class . '::__construct($' . $parameter->getName() . ') defaults to the marker';
                }
            }
        }

        self::assertSame([], $offenders);
    }
}
