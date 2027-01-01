<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Translation;

use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\Framework\Translation\MissingTexts;
use Middag\Framework\Translation\TranslationProbeInterface;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpPluginOptions;
use Middag\WordPress\Translation\WpTranslator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * WP-012 rule 29.
 *
 * @internal
 */
final class WpTranslatorBindingTest extends TestCase
{
    use TranslatorStubState;

    #[Test]
    public function implementsContractsAndProbeWithComponentDomain(): void
    {
        $translator = new WpTranslator(new WpComponentContext('acme', '1.0.0'));
        $GLOBALS['__wp_test_translations']['acme']['greeting'] = 'Olá';

        self::assertInstanceOf(TranslatorInterface::class, $translator);
        self::assertInstanceOf(TranslationProbeInterface::class, $translator);
        self::assertSame('Olá', $translator->trans('greeting'), 'the text domain defaults to the component name');

        $reflection = new ReflectionClass(WpTranslator::class);
        self::assertTrue($reflection->isFinal());
        self::assertTrue($reflection->isReadOnly());
        self::assertSame([], array_values(array_filter($reflection->getProperties(), static fn (ReflectionProperty $p): bool => $p->isStatic())));
        self::assertSame([], array_values(array_filter($reflection->getMethods(), static fn (ReflectionMethod $m): bool => $m->isStatic() && $m->getDeclaringClass()->getName() === WpTranslator::class)));

        $builder = new ContainerBuilder();
        (new WpBootstrap(
            new WpComponentContext('acme', '1.0.0'),
            new WpPluginOptions(pluginFile: __DIR__ . '/acme.php', componentName: 'acme', tablePrefix: 'acme_', textDomain: 'acme-text'),
        ))->configure($builder);

        $definition = $builder->getDefinition(TranslatorInterface::class);
        self::assertSame(WpTranslator::class, $definition->getClass());
        self::assertEquals(
            [new Reference(HostComponentContextInterface::class), 'acme-text', [], new Reference(MissingTexts::class, ContainerBuilder::NULL_ON_INVALID_REFERENCE)],
            $definition->getArguments(),
        );
        self::assertSame(TranslatorInterface::class, (string) $builder->getAlias(TranslationProbeInterface::class));
    }
}
