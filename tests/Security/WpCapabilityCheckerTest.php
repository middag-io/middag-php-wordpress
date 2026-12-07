<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Security;

use Middag\Framework\Http\Auth\CapabilityReference;
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Auth\DeclarationScope;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Contract\CapabilityDefinitionInterface;
use Middag\WordPress\Security\WpCapabilityChecker;
use Middag\WordPress\Security\WpCapabilityMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use RuntimeException;
use Stringable;

/**
 * WP-008, rule 9.
 *
 * @internal
 */
#[CoversClass(WpCapabilityChecker::class)]
final class WpCapabilityCheckerTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_test_caps'] = ['acme_manage' => true, 'acme_edit_order' => true];
        $GLOBALS['__wp_test_cap_calls'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_caps'], $GLOBALS['__wp_test_cap_calls']);
    }

    #[Test]
    public function anUnmappedKeyIsDenied(): void
    {
        self::assertInstanceOf(CapabilityCheckerInterface::class, $this->checker());
        self::assertFalse($this->checker()->isGranted($this->requirement('unknown.key')));
        self::assertSame([], $GLOBALS['__wp_test_cap_calls']);
        self::assertTrue($this->checker()->isGranted($this->requirement('acme.manage')));
    }

    #[Test]
    public function aNonSystemScopeIsDeniedUnlessObjectScoped(): void
    {
        $scoped = $this->requirement('acme.manage')->withDeclarationScope(new DeclarationScope('course', 5));

        self::assertFalse($this->checker()->isGranted($scoped));
    }

    #[Test]
    public function anInvalidObjectIdIsDenied(): void
    {
        self::assertFalse($this->checker()->isGranted($this->requirement('acme.edit_order', ['instanceid' => -1])));
        self::assertFalse($this->checker()->isGranted($this->requirement('acme.edit_order', ['instanceid' => 'abc'])));
    }

    #[Test]
    public function objectIdFollowsTheOrderOfWp005(): void
    {
        $requirement = $this->requirement('acme.edit_order', ['instanceid' => 42])->withDeclarationScope(new DeclarationScope(null, 9));

        self::assertTrue($this->checker()->isGranted($requirement));
        self::assertSame(['capability' => 'acme_edit_order', 'args' => [42]], $GLOBALS['__wp_test_cap_calls'][0]);

        $GLOBALS['__wp_test_cap_calls'] = [];
        self::assertTrue($this->checker()->isGranted($this->requirement('acme.edit_order')->withDeclarationScope(new DeclarationScope(null, 9))));
        self::assertSame([9], $GLOBALS['__wp_test_cap_calls'][0]['args']);
    }

    #[Test]
    public function zeroIsAGlobalCheck(): void
    {
        self::assertTrue($this->checker()->isGranted($this->requirement('acme.edit_order', ['instanceid' => 0])));
        self::assertSame([], $GLOBALS['__wp_test_cap_calls'][0]['args']);
    }

    #[Test]
    public function neverThrowsAndLogsTheFailure(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->lines[] = (string) $level;
            }
        };
        $definition = new class implements CapabilityDefinitionInterface {
            public function capabilityReference(): CapabilityReference
            {
                throw new RuntimeException('broken definition');
            }

            public function capabilityOptions(): array
            {
                return [];
            }
        };
        $checker = new WpCapabilityChecker($this->map(), $logger);

        self::assertFalse($checker->isGranted(new CapabilityRequirement(definition: $definition)));
        self::assertSame(['error'], $logger->lines);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function requirement(string $key, array $options = []): CapabilityRequirement
    {
        return new CapabilityRequirement(reference: new CapabilityReference($key), options: $options);
    }

    private function checker(): WpCapabilityChecker
    {
        return new WpCapabilityChecker($this->map(), new NullLogger());
    }

    private function map(): WpCapabilityMap
    {
        return new WpCapabilityMap(['acme.manage' => 'acme_manage', 'acme.edit_order' => 'acme_edit_order'], ['acme_manage', 'acme_edit_order'], ['acme.edit_order']);
    }
}
