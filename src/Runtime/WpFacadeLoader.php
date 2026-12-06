<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Runtime;

use LogicException;
use Middag\Framework\Kernel\Contract\FacadeInterface;
use Middag\Framework\Kernel\Contract\FacadeLoaderInterface;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Kernel\Facade\HookFacade;

/**
 * The closed exit of the facade classes of a product (WP-011, "Facades").
 *
 * The base kernel hands it the product's facade base, its hook facade and the
 * facades discovery and the framework defaults found. {@see getDefinitions()}
 * checks each class, reads its slot with `AbstractFacade::slotOf()` and refuses
 * a class on the default slot (`HookFacade` without a subclass included) or on
 * any slot other than the facade base's (a facade of another product would
 * read that product's container), then
 * returns every class once, keyed by its short name, the hook facade included;
 * the kernel hands the values to `KernelPasses::register()`. Two distinct
 * classes with one short name are refused: the map could keep only one of
 * them, and the other facade would never be swappable. The library ships no facade
 * base and no concrete facade: a library base would put every product in one
 * slot.
 *
 * @experimental it implements `FacadeLoaderInterface`, which is experimental in the framework
 */
final readonly class WpFacadeLoader implements FacadeLoaderInterface
{
    /**
     * @param class-string                        $productKernel the product kernel class, named by every failure
     * @param class-string                        $facadeBase    the product's facade base, which owns its facade slot
     * @param class-string<HookFacade>            $hookFacade    the product's hook facade
     * @param list<class-string<FacadeInterface>> $facades       the facades discovery and the framework defaults found
     */
    public function __construct(
        private string $productKernel,
        private string $facadeBase,
        private string $hookFacade,
        private array $facades,
    ) {}

    /**
     * Run the check; the result is {@see getDefinitions()}.
     *
     * @throws LogicException when a class is not a facade or resolves through another slot than the facade base's
     */
    public function load(): void
    {
        $this->getDefinitions();
    }

    /**
     * Check every facade class and return each once, by short name, the hook facade last.
     *
     * @return array<string, class-string<FacadeInterface>>
     *
     * @throws LogicException when a class is not a facade, resolves through the default facade slot or another slot than the facade base's, or shares its short name with another facade
     */
    public function getDefinitions(): array
    {
        $classes = [];
        $productSlot = is_subclass_of($this->facadeBase, AbstractFacade::class) ? AbstractFacade::slotOf($this->facadeBase) : null;

        foreach ([...$this->facades, $this->hookFacade] as $facade) {
            if (!is_subclass_of($facade, FacadeInterface::class)) {
                throw new LogicException(sprintf(
                    'The class "%s" of %s is not a facade: it must implement %s, as the facade base "%s" does.',
                    $facade,
                    $this->productKernel,
                    FacadeInterface::class,
                    $this->facadeBase,
                ));
            }

            if (!is_subclass_of($facade, AbstractFacade::class) || AbstractFacade::slotOf($facade) === AbstractFacade::class) {
                throw new LogicException(sprintf(
                    'The facade "%s" of %s resolves through the default facade slot; a product facade extends the facade base "%s", which declares the product\'s own slot.',
                    $facade,
                    $this->productKernel,
                    $this->facadeBase,
                ));
            }

            if (AbstractFacade::slotOf($facade) !== $productSlot) {
                throw new LogicException(sprintf(
                    'The facade "%s" of %s resolves through the facade slot "%s", not the product\'s slot "%s": it would read another product\'s container. A product facade extends the facade base "%s".',
                    $facade,
                    $this->productKernel,
                    AbstractFacade::slotOf($facade),
                    $productSlot,
                    $this->facadeBase,
                ));
            }

            $shortName = $this->shortName($facade);

            if (isset($classes[$shortName]) && $classes[$shortName] !== $facade) {
                throw new LogicException(sprintf(
                    'The facades "%s" and "%s" of %s share the short name "%s"; rename one, since the facade definitions are keyed by short name.',
                    $classes[$shortName],
                    $facade,
                    $this->productKernel,
                    $shortName,
                ));
            }

            $classes[$shortName] = $facade;
        }

        return $classes;
    }

    /**
     * The class name without its namespace.
     */
    private function shortName(string $class): string
    {
        $separator = strrpos($class, '\\');

        return $separator === false ? $class : substr($class, $separator + 1);
    }
}
