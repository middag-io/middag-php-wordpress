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
use Middag\Framework\Kernel\StartErrors;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Keeps site values out of the dumped container.
 *
 * A container parameter is written into the dump. Only the parameters of a
 * closed list may exist: `kernel.debug` and the framework's own names (the
 * module loader's `middag.modules` and the adapter's
 * `middag.modules.discovered` hold class names, never a site value). Any
 * other parameter fails the compile and names itself, so no value of
 * `wp-config.php` or of an option reaches the file.
 *
 * It runs last, in `TYPE_AFTER_REMOVING` at {@see PRIORITY}: after Symfony
 * removed the scalar build parameters (a name that starts with a dot) and
 * after the framework dropped `.middag.messenger.transports`. Symfony keeps
 * an array build parameter for placeholder resolution and the dump then
 * writes it, so one that is still there is checked like any other name. A plugin reads its
 * configuration at run time through `ConfigResolverInterface`.
 *
 * @internal
 */
final readonly class WpDumpParametersPass implements CompilerPassInterface
{
    /** After the framework's `DropTransportsParameterPass` (-4096). */
    public const int PRIORITY = -4200;

    /** The parameters a container of the adapter may hold. */
    public const array ALLOWED = [
        'kernel.debug',
        'event_dispatcher.event_aliases',
        'middag.auth_challenge',
        'middag.cache.failure_pause',
        'middag.controller_classes',
        'middag.environment',
        'middag.event_dispatcher.registered',
        'middag.facade_base',
        'middag.log.app_part',
        'middag.messenger.failure_transport',
        'middag.messenger.routing',
        'middag.messenger.topology_recorded',
        'middag.modules',
        'middag.modules.discovered',
        'middag.request_id.trusted_callers',
        'middag.schedule.timezone',
        'middag.session.attributes_key',
        'middag.session.bound',
        'middag.session.csrf_namespace',
        'middag.session.errors_key',
        'middag.session.flash_key',
        'middag.session.host',
        'middag.session.host_storage',
        'middag.version',
    ];

    /**
     * @param bool $early whether it runs before the end of the compile, where it tells its error with the others; a name that starts with a dot is left for the last run
     */
    public function __construct(private bool $early = false) {}

    /**
     * @throws LogicException when a parameter outside the list exists
     */
    public function process(ContainerBuilder $container): void
    {
        $refused = array_values(array_filter(
            array_map(strval(...), array_keys($container->getParameterBag()->all())),
            fn (string $name): bool => !\in_array($name, self::ALLOWED, true) && !($this->early && str_starts_with($name, '.')),
        ));

        if ($refused === []) {
            return;
        }

        $error = new LogicException(sprintf(
            \count($refused) === 1
                ? 'The container parameter "%s" is not allowed: the dumped container holds no site value. Read configuration at run time through ConfigResolverInterface.'
                : 'The container parameters "%s" are not allowed: the dumped container holds no site value. Read configuration at run time through ConfigResolverInterface.',
            implode('", "', $refused),
        ));

        if (!$this->early) {
            throw $error;
        }

        $errors = StartErrors::of($container);
        $errors->add($error);
        $errors->settle();
    }
}
