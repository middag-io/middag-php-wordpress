<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Exception;

use Middag\Framework\Exception\MiddagException;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Exception\MiddagPersistenceException;
use Middag\WordPress\Exception\HookRegistrationException;
use Middag\WordPress\Exception\SettingsRenderException;
use Middag\WordPress\Exception\WordPressAdapterException;
use Middag\WordPress\Exception\WordPressDatabaseException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class ExceptionHierarchyTest extends TestCase
{
    #[Test]
    public function baseExtendsTheFrameworkInfrastructureException(): void
    {
        self::assertSame(MiddagInfrastructureException::class, get_parent_class(WordPressAdapterException::class));
        self::assertTrue(is_subclass_of(WordPressAdapterException::class, MiddagException::class));
        self::assertTrue(is_subclass_of(WordPressAdapterException::class, RuntimeException::class));
    }

    #[Test]
    public function everyAdapterExceptionExtendsTheBase(): void
    {
        foreach ([HookRegistrationException::class, SettingsRenderException::class] as $class) {
            self::assertSame(WordPressAdapterException::class, get_parent_class($class), $class);
        }
    }

    #[Test]
    public function aFailureOfTheDatabaseIsThePersistenceExceptionOfTheFramework(): void
    {
        self::assertSame(MiddagPersistenceException::class, get_parent_class(WordPressDatabaseException::class));
    }
}
