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

use ArrayAccess;
use Middag\Framework\Http\Auth\CapabilityReference;
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Auth\DeclarationScope;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Contract\CapabilityDefinitionInterface;
use Middag\WordPress\Security\WpCapabilityChecker;
use Middag\WordPress\Security\WpCapabilityMap;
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
    public function onlyAKeyOfTheMapIsDeclaredWhoeverHasIt(): void
    {
        $GLOBALS['__wp_test_caps'] = [];

        self::assertTrue($this->checker()->declares('acme.manage'));
        self::assertFalse($this->checker()->declares('acme.mangae'), 'a typo is known as one before anybody asks for the page');
        self::assertFalse($this->checker()->declares('manage_options'), 'a WordPress capability is not a key');
        self::assertSame([], $GLOBALS['__wp_test_cap_calls'], 'it needs no user');
    }

    #[Test]
    public function anUnmappedKeyIsDeniedWithAWarningThatNamesTheKey(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, string, array<string, mixed>}> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message, $context];
            }
        };
        $checker = new WpCapabilityChecker($this->map(), $logger);

        self::assertFalse($checker->isGranted($this->requirement('unknown.key')));
        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0][0]);
        self::assertSame(['key' => 'unknown.key'], $logger->records[0][2]);
        self::assertStringContainsString('{key}', $logger->records[0][1]);

        // A mapped key logs nothing.
        self::assertTrue($checker->isGranted($this->requirement('acme.manage')));
        self::assertCount(1, $logger->records);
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

    #[Test]
    public function superAdminPassesExistingCapabilitiesOnly(): void
    {
        // A network super admin, as WP_User::has_cap() answers for one
        // (wp-includes/class-wp-user.php:784): every capability but
        // do_not_allow, whatever the role holds.
        $GLOBALS['__wp_test_multisite'] = true;
        $GLOBALS['__wp_test_super_admins'] = [7];
        $GLOBALS['__wp_test_user_id'] = 7;
        $GLOBALS['__wp_test_caps'] = new class implements ArrayAccess {
            public function offsetExists(mixed $offset): bool
            {
                return true;
            }

            public function offsetGet(mixed $offset): bool
            {
                return $offset !== 'do_not_allow';
            }

            public function offsetSet(mixed $offset, mixed $value): void {}

            public function offsetUnset(mixed $offset): void {}
        };

        try {
            self::assertTrue(is_super_admin());
            $map = new WpCapabilityMap(['acme.manage' => 'acme_manage', 'acme.edit_order' => 'acme_edit_order', 'acme.blocked' => 'do_not_allow'], ['acme_manage', 'acme_edit_order', 'do_not_allow'], ['acme.edit_order']);
            $checker = new WpCapabilityChecker($map, new NullLogger());

            // A capability of the plugin's map passes, as WordPress decides it.
            self::assertTrue($checker->isGranted($this->requirement('acme.manage')));
            self::assertTrue($checker->isGranted($this->requirement('acme.edit_order', ['instanceid' => 42])));
            self::assertSame([['capability' => 'acme_manage', 'args' => []], ['capability' => 'acme_edit_order', 'args' => [42]]], $GLOBALS['__wp_test_cap_calls']);

            // A key the map does not hold is denied before WordPress is asked:
            // the super admin's has_cap() never widens the plugin's table.
            $GLOBALS['__wp_test_cap_calls'] = [];
            self::assertFalse($checker->isGranted($this->requirement('unknown.key')));
            self::assertFalse($checker->isGranted($this->requirement('acme.manage')->withDeclarationScope(new DeclarationScope('course', 5))));
            self::assertFalse($checker->isGranted($this->requirement('acme.edit_order', ['instanceid' => -1])));
            self::assertSame([], $GLOBALS['__wp_test_cap_calls']);

            // do_not_allow grants nothing, to the super admin either.
            self::assertFalse($checker->isGranted($this->requirement('acme.blocked')));
            self::assertSame([['capability' => 'do_not_allow', 'args' => []]], $GLOBALS['__wp_test_cap_calls']);

            // The checker adds no super-admin shortcut of its own.
            $source = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Security/WpCapabilityChecker.php');
            self::assertStringNotContainsString('is_super_admin', $source);
            self::assertStringNotContainsString('is_multisite', $source);
        } finally {
            unset($GLOBALS['__wp_test_multisite'], $GLOBALS['__wp_test_super_admins'], $GLOBALS['__wp_test_user_id']);
        }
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
