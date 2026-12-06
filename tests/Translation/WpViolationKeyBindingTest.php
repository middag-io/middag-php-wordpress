<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Translation;

use Middag\Framework\Http\Serializer\RequestSerializerDefinitions;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\WordPress\Runtime\WpBootstrap;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Runtime\WpProductOptions;
use Middag\WordPress\Translation\WpTranslator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * WP-012, item 36: the Validator and the violation keys use the product's
 * translator.
 *
 * @internal
 */
#[CoversClass(WpBootstrap::class)]
#[CoversClass(WpTranslator::class)]
final class WpViolationKeyBindingTest extends TestCase
{
    use TranslatorStubState;

    #[Test]
    public function keysResolveInTheProductTextDomain(): void
    {
        $GLOBALS['__wp_test_translations']['acme']['This value should not be blank.'] = 'Não pode ficar vazio.';
        $GLOBALS['__wp_test_translations']['acme']['validation.not_blank'] = 'Obrigatório.';

        $builder = new ContainerBuilder();
        (new WpBootstrap(
            new WpComponentContext('acme', '1.0.0'),
            new WpProductOptions(pluginFile: __DIR__ . '/acme.php', componentName: 'acme', tablePrefix: 'acme_'),
        ))->configure($builder);
        FrameworkDefaults::register($builder, [], false);
        KernelPasses::register($builder);
        $builder->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                foreach ([RequestSerializerDefinitions::VALIDATOR_ID, ViolationKeyMap::class, TranslatorInterface::class] as $id) {
                    if ($container->has($id)) {
                        $container->findDefinition($id)->setPublic(true);
                    }
                }
            }
        }, PassConfig::TYPE_BEFORE_OPTIMIZATION, -100);
        $builder->compile();

        $validator = $builder->get(RequestSerializerDefinitions::VALIDATOR_ID);
        self::assertInstanceOf(ValidatorInterface::class, $validator);
        $violations = $validator->validate('', new NotBlank());
        self::assertSame('Não pode ficar vazio.', $violations->get(0)->getMessage());

        $keyMap = $builder->get(ViolationKeyMap::class);
        self::assertInstanceOf(ViolationKeyMap::class, $keyMap);
        $key = $keyMap->keyFor($violations->get(0));
        self::assertSame('validation.not_blank', $key);

        $translator = $builder->get(TranslatorInterface::class);
        self::assertInstanceOf(WpTranslator::class, $translator);
        self::assertSame('Obrigatório.', $translator->trans($key, [], 'validators'));
        self::assertNotInstanceOf(TranslatorBagInterface::class, $translator);
    }
}
