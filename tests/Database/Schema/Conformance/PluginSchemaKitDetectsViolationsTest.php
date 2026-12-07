<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Database\Schema\Conformance;

use Middag\WordPress\Database\Schema\Conformance\PluginSchemaConformanceTestCase;
use Middag\WordPress\Tests\Database\Schema\Fixtures\OwnersSchema;
use Middag\WordPress\Tests\Database\Schema\Fixtures\WidgetsSchema;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The schema kit fails a product whose schema misses a column or a table its
 * domain uses (WP-012 rule 46).
 *
 * @internal
 */
#[CoversClass(PluginSchemaConformanceTestCase::class)]
final class PluginSchemaKitDetectsViolationsTest extends TestCase
{
    #[Test]
    public function failsOnMissingDomainColumn(): void
    {
        $this->assertKitFails(['widgets' => ['id', 'title', 'weight']], '"widgets.weight"');
        $this->assertKitFails(['invoices' => ['id']], '"invoices"');

        // The same schema with the columns it declares passes.
        $this->kit(['widgets' => ['id', 'title', 'quantity'], 'owners' => ['id']])->everyDomainTableHasASchemaClassWithEveryColumn();
    }

    /**
     * @param array<string, list<string>> $domain
     */
    private function assertKitFails(array $domain, string $named): void
    {
        try {
            $this->kit($domain)->everyDomainTableHasASchemaClassWithEveryColumn();
        } catch (AssertionFailedError $assertionFailedError) {
            self::assertStringContainsString($named, $assertionFailedError->getMessage());

            return;
        }

        self::fail('The kit passed a schema that misses ' . $named . '.');
    }

    /**
     * @param array<string, list<string>> $domain
     */
    private function kit(array $domain): PluginSchemaConformanceTestCase
    {
        return new class('everyDomainTableHasASchemaClassWithEveryColumn', $domain) extends PluginSchemaConformanceTestCase {
            /**
             * @param array<string, list<string>> $domain
             */
            public function __construct(string $name, private readonly array $domain)
            {
                parent::__construct($name);
            }

            protected function schemaClasses(): array
            {
                return [WidgetsSchema::class, OwnersSchema::class];
            }

            protected function domainColumns(): array
            {
                return $this->domain;
            }

            protected function productPrefix(): string
            {
                return 'acme_';
            }
        };
    }
}
