<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\Framework\Kernel\Contract\HostKernelInterface;
use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Runtime\WpPluginOptions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @internal
 */
final class KernelSignatureTest extends TestCase
{
    /**
     * The members of WP-011 "WpKernel", as `modifiers name(parameters): return`.
     */
    private const array SIGNATURES = [
        'init' => 'final public static init(): void',
        'isUninstalling' => 'final public static isUninstalling(string $tablePrefix): bool',
        'handle' => 'final public static handle(): void',
        'container' => 'final public static container(): ' . ContainerInterface::class,
        'dispatch' => 'final public static dispatch(object $event, ?string $eventName = NULL): object',
        'get' => 'final public static get(string $id): object',
        'swap' => 'final public static swap(string $id, object $instance): void',
        'activate' => 'final public static activate(bool $networkWide = false): void',
        'deactivate' => 'final public static deactivate(bool $networkWide = false): void',
        'diagnosticChecks' => 'final public static diagnosticChecks(): array',
        'claimMainRequest' => 'final public static claimMainRequest(string $component): bool',
        'servingComponent' => 'final public static servingComponent(): ?string',
        'claimShutdownGuard' => 'final public static claimShutdownGuard(): bool',
        'uninstall' => 'final public static uninstall(): void',
        'resetAll' => 'final public static resetAll(): void',
        'plugin' => 'abstract protected static plugin(): ' . WpPluginOptions::class,
        'facadeBase' => 'abstract protected static facadeBase(): string',
        'hookFacade' => 'abstract protected static hookFacade(): string',
        'modelBase' => 'abstract protected static modelBase(): string',
        'messengerOptions' => 'abstract protected static messengerOptions(): ' . MessengerOptions::class,
        'moduleDirectories' => 'abstract protected static moduleDirectories(): array',
        'wire' => 'abstract protected wire(): void',
        'schemaClasses' => 'protected static schemaClasses(): array',
        'hostEntries' => 'protected static hostEntries(): array',
        'services' => 'protected static services(' . ContainerBuilder::class . ' $builder): void',
        'onActivate' => 'protected static onActivate(): void',
        'beforeSchemaUpgrade' => 'protected static beforeSchemaUpgrade(int $fromVersion, int $toVersion, ' . WpdbConnectionAdapter::class . ' $connection): void',
        'onDeactivate' => 'protected static onDeactivate(): void',
        'onUninstall' => 'protected static onUninstall(): void',
        'on' => 'final protected on(string $hook, Closure $callback, int $priority = 10, int $acceptedArgs = 1): void',
        'shortcode' => 'final protected shortcode(string $tag, Closure $callback): void',
        'component' => 'final public component(): ' . HostComponentContextInterface::class,
    ];

    #[Test]
    public function theBaseImplementsTheStaticContract(): void
    {
        $kernel = new ReflectionClass(WpKernel::class);

        self::assertTrue($kernel->isAbstract());
        self::assertTrue($kernel->implementsInterface(HostKernelInterface::class));
        self::assertStringContainsString('@api', (string) $kernel->getDocComment());
        self::assertStringNotContainsString('@experimental', (string) $kernel->getDocComment());

        foreach ((new ReflectionClass(HostKernelInterface::class))->getMethods() as $contract) {
            $method = $kernel->getMethod($contract->getName());
            self::assertTrue($method->isStatic() && $method->isFinal(), $contract->getName() . ' must be final and static.');
        }
    }

    #[Test]
    public function theMembersKeepTheirSignatures(): void
    {
        $actual = [];

        foreach ((new ReflectionClass(WpKernel::class))->getMethods() as $method) {
            if ($method->getDeclaringClass()->getName() !== WpKernel::class || $method->isPrivate() || $method->isConstructor()) {
                continue;
            }

            $actual[$method->getName()] = $this->signature($method);
        }

        $expected = self::SIGNATURES;
        ksort($expected);
        ksort($actual);

        self::assertSame($expected, $actual);
    }

    private function signature(ReflectionMethod $method): string
    {
        $modifiers = implode(' ', array_filter([
            $method->isAbstract() ? 'abstract' : null,
            $method->isFinal() ? 'final' : null,
            $method->isPublic() ? 'public' : 'protected',
            $method->isStatic() ? 'static' : null,
        ]));

        $parameters = implode(', ', array_map($this->parameter(...), $method->getParameters()));
        $return = $method->getReturnType();

        return sprintf('%s %s(%s): %s', $modifiers, $method->getName(), $parameters, $return instanceof ReflectionNamedType ? ($return->allowsNull() && $return->getName() !== 'mixed' ? '?' : '') . $return->getName() : (string) $return);
    }

    private function parameter(ReflectionParameter $parameter): string
    {
        $type = $parameter->getType();
        $text = ($type instanceof ReflectionNamedType ? ($type->allowsNull() ? '?' : '') . $type->getName() : (string) $type) . ' $' . $parameter->getName();

        if ($parameter->isDefaultValueAvailable()) {
            $text .= ' = ' . var_export($parameter->getDefaultValue(), true);
        }

        return $text;
    }
}
