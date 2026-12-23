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

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use Symfony\Component\DependencyInjection\ContainerInterface as SymfonyContainerInterface;

/**
 * WP-011, locators: no class of `src/` takes a PSR-11 container to look a
 * service up. Every member typed with the generic PSR-11 or Symfony
 * `ContainerInterface` is in the closed
 * list below, each for a reason other than a lookup; the list never outlives
 * the code.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoContainerLookupTest extends TestCase
{
    /**
     * @var array<string, string> member => why it holds or passes a container
     */
    private const array SANCTIONED = [
        'Runtime\WpKernel::$container' => 'the kernel owns the plugin container it built',
        'Runtime\WpKernel::container()' => 'the kernel hands its own container out',
        'Runtime\WpKernel::bindSlots()' => 'binds the facade and Model slots to the container',
        'Runtime\WpContainerCache::load()' => 'loads the dumped container',
        'Runtime\WpModules::run()' => 'passes the container to the framework module contract',
        'Http\Contract\RouterInterface::scanAnnotations()' => 'passes the container to the framework route loader',
        'Http\Routing\WpRouter::scanAnnotations()' => 'passes the container to the framework route loader',
        'Http\Controller\AbstractWpRestController::$container' => 'the container role of FW-014',
        'Http\Controller\AbstractWpRestController::setContainer()' => 'the container role of FW-014',
        'Http\Controller\AbstractWpRestController::container()' => 'the container role of FW-014',
    ];

    #[Test]
    public function noClassTypesAPsrContainerForALookup(): void
    {
        $found = [];

        foreach (array_keys(SourceTokens::all()) as $file) {
            $class = 'Middag\WordPress\\' . str_replace('/', '\\', substr($file, 0, -4));

            if (!class_exists($class) && !interface_exists($class) && !trait_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);
            $short = substr($class, \strlen('Middag\WordPress\\'));

            foreach ($reflection->getProperties() as $property) {
                if ($property->getDeclaringClass()->getName() === $class && $this->isContainer($property->getType())) {
                    $found[] = $short . '::$' . $property->getName();
                }
            }

            foreach ($reflection->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }

                $typed = $this->isContainer($method->getReturnType());

                foreach ($method->getParameters() as $parameter) {
                    $typed = $typed || $this->isContainer($parameter->getType());
                }

                if ($typed) {
                    $found[] = $short . '::' . $method->getName() . '()';
                }
            }
        }

        sort($found);
        $sanctioned = array_keys(self::SANCTIONED);
        sort($sanctioned);

        self::assertSame($sanctioned, $found, 'a member typed with a PSR-11 container is a lookup unless it is in the closed list');
    }

    private function isContainer(?ReflectionType $type): bool
    {
        $types = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];

        foreach ($types as $named) {
            // The generic container types only: a ServiceLocator is the
            // locator WP-011 asks for, and a ContainerBuilder is compile time.
            if ($named instanceof ReflectionNamedType && \in_array($named->getName(), [ContainerInterface::class, SymfonyContainerInterface::class], true)) {
                return true;
            }
        }

        return false;
    }
}
