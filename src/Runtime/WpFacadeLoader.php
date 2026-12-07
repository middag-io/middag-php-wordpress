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
use ReflectionClass;

/**
 * The closed exit of the facade classes of a plugin (WP-011, "Facades").
 *
 * The base kernel hands it the plugin's facade base, its hook facade and the
 * facades discovery and the framework defaults found. {@see getDefinitions()}
 * checks each class, reads its slot with `AbstractFacade::slotOf()` and refuses
 * a class on the default slot (`HookFacade` without a subclass included) or on
 * any slot other than the facade base's (a facade of another plugin would
 * read that plugin's container), then
 * returns every class once, keyed by its short name, the hook facade included;
 * the kernel hands the values to `KernelPasses::register()`. Two distinct
 * classes with one short name are refused: the map could keep only one of
 * them, and the other facade would never be swappable. The library ships no facade
 * base and no concrete facade: a library base would put every plugin in one
 * slot.
 *
 * @api
 */
final readonly class WpFacadeLoader implements FacadeLoaderInterface
{
    /**
     * @param class-string                        $pluginKernel the plugin kernel class, named by every failure
     * @param class-string                        $facadeBase   the plugin's facade base, which owns its facade slot
     * @param class-string<HookFacade>            $hookFacade   the plugin's hook facade
     * @param list<class-string<FacadeInterface>> $facades      the facades discovery and the framework defaults found
     */
    public function __construct(
        private string $pluginKernel,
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
        $pluginSlot = is_subclass_of($this->facadeBase, AbstractFacade::class) ? AbstractFacade::slotOf($this->facadeBase) : null;

        foreach ([...$this->facades, $this->hookFacade] as $facade) {
            if (!is_subclass_of($facade, FacadeInterface::class)) {
                throw new LogicException(sprintf(
                    'The class "%s" of %s is not a facade: it must implement %s, as the facade base "%s" does.',
                    $facade,
                    $this->pluginKernel,
                    FacadeInterface::class,
                    $this->facadeBase,
                ));
            }

            if (!is_subclass_of($facade, AbstractFacade::class) || AbstractFacade::slotOf($facade) === AbstractFacade::class) {
                throw new LogicException(sprintf(
                    'The facade "%s" of %s resolves through the default facade slot; a plugin facade extends the facade base "%s", which declares the plugin\'s own slot.',
                    $facade,
                    $this->pluginKernel,
                    $this->facadeBase,
                ));
            }

            if (AbstractFacade::slotOf($facade) !== $pluginSlot) {
                throw new LogicException(sprintf(
                    'The facade "%s" of %s resolves through the facade slot "%s", not the plugin\'s slot "%s": it would read another plugin\'s container. A plugin facade extends the facade base "%s".',
                    $facade,
                    $this->pluginKernel,
                    AbstractFacade::slotOf($facade),
                    $pluginSlot,
                    $this->facadeBase,
                ));
            }

            // The declared name and short name, whatever the spelling of the
            // class-string: a leading backslash or another letter case names
            // the same class and is no collision.
            $reflection = new ReflectionClass($facade);
            $facade = $reflection->getName();
            $shortName = $reflection->getShortName();

            if (isset($classes[$shortName]) && $classes[$shortName] !== $facade) {
                throw new LogicException(sprintf(
                    'The facades "%s" and "%s" of %s share the short name "%s"; rename one, since the facade definitions are keyed by short name.',
                    $classes[$shortName],
                    $facade,
                    $this->pluginKernel,
                    $shortName,
                ));
            }

            $classes[$shortName] = $facade;
        }

        return $classes;
    }
}
