<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Controller;

use Middag\Framework\Http\Contract\ContainerAwareInterface;
use Middag\Framework\Http\Contract\RequestHandlingInterface;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\WordPress\Http\Controller\AbstractWpController;
use Middag\WordPress\Http\Controller\AbstractWpRestController;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * WP-001 rule 5: a page controller and a REST controller share no parent.
 * Both are container aware (FW-014); only the page base has the request
 * role, through the framework's controller base.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class ControllerBasesTest extends TestCase
{
    #[Test]
    public function theTwoBasesShareNoParentBeyondTheFrameworkRoles(): void
    {
        $page = new ReflectionClass(AbstractWpController::class);
        $rest = new ReflectionClass(AbstractWpRestController::class);

        self::assertSame(AbstractController::class, $page->getParentClass()?->getName());
        self::assertFalse($rest->getParentClass(), 'the REST base extends nothing');
        self::assertSame([], array_values(array_intersect($this->ancestors($page), $this->ancestors($rest))), 'no shared parent class');

        // What they share is the framework's container role, nothing more.
        self::assertSame([ContainerAwareInterface::class], array_values(array_intersect($page->getInterfaceNames(), $rest->getInterfaceNames())));
        self::assertTrue($page->implementsInterface(RequestHandlingInterface::class));
        self::assertFalse($rest->implementsInterface(RequestHandlingInterface::class));
    }

    /**
     * @param ReflectionClass<object> $class
     *
     * @return list<string>
     */
    private function ancestors(ReflectionClass $class): array
    {
        $names = [];

        while (($class = $class->getParentClass()) !== false) {
            $names[] = $class->getName();
        }

        return $names;
    }
}
