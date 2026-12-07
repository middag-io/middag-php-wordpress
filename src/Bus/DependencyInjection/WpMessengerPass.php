<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Bus\DependencyInjection;

use Middag\Framework\Bus\DependencyInjection\MessengerConfigurator;
use Middag\Framework\Bus\DependencyInjection\RecurringCommandPass;
use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use Middag\WordPress\Bus\WpActionSchedulerTransportFactory;
use Middag\WordPress\Bus\WpFailureRoute;
use Middag\WordPress\Bus\WpFailureTransportFactory;
use Middag\WordPress\Bus\WpMessengerTask;
use Middag\WordPress\Bus\WpUserContextMiddleware;
use Middag\WordPress\Exception\WordPressConfigurationException;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The compile checks and wiring of the messenger on WordPress (WP-010,
 * rules 11, 18, 27 and 31). It runs after the framework's recurring pass and
 * before Symfony's `MessengerPass`, and it:
 *
 * - refuses a `scheduler.task` tag: no process consumes a Symfony schedule on
 *   WordPress;
 * - refuses a `#[RecurringCommand]` declaration: no recurring command runs on
 *   WordPress yet, so a declaration would never run;
 * - refuses a host transport whose failure transport is missing, in memory,
 *   synchronous, not a `wp-failure://` one or on another table than
 *   `WpPluginOptions::$failureTable`;
 * - inserts {@see WpUserContextMiddleware} into every bus between
 *   `failed_message_processing_middleware` and `send_message`, through the
 *   framework's extension point.
 *
 * @internal
 */
final readonly class WpMessengerPass implements CompilerPassInterface
{
    public const int PRIORITY = 9;

    private const string TRANSPORT_PREFIX = 'messenger.transport.';

    public function __construct(
        private string $component,
        private ?string $failureTable,
    ) {}

    public function process(ContainerBuilder $container): void
    {
        $tasks = array_keys($container->findTaggedServiceIds('scheduler.task'));

        if ($tasks !== []) {
            throw new WordPressConfigurationException(sprintf('No process consumes a Symfony schedule on WordPress; remove #[AsCronTask] or #[AsPeriodicTask] from: %s.', implode(', ', $tasks)));
        }

        $this->refuseRecurringCommands($container);

        $hostTransports = $this->checkTransports($container);
        $this->insertMiddleware($container);

        if ($container->hasDefinition(WpMessengerTask::class)) {
            $container->getDefinition(WpMessengerTask::class)->replaceArgument(3, array_keys($hostTransports));
        }

        if ($container->hasDefinition(WpFailureRoute::class)) {
            $container->getDefinition(WpFailureRoute::class)->replaceArgument(0, new ServiceLocatorArgument(array_map(
                static fn (string $failure): Reference => new Reference(self::TRANSPORT_PREFIX . $failure),
                $hostTransports,
            )));
        }
    }

    /**
     * Refuses every `#[RecurringCommand]`, read from the framework's tag and
     * from its catalog, so a declaration is refused even when the catalog is
     * missing or written differently: a declaration that compiles here would
     * never run.
     */
    private function refuseRecurringCommands(ContainerBuilder $container): void
    {
        $commands = [];

        foreach (array_keys($container->findTaggedResourceIds(RecurringCommandPass::TAG)) as $id) {
            $commands[] = $container->hasDefinition($id) ? ($container->getDefinition($id)->getClass() ?? $id) : $id;
        }

        if ($container->hasDefinition(RecurringCommandCatalog::class)) {
            $entries = $container->getDefinition(RecurringCommandCatalog::class)->getArguments()[0] ?? null;

            if (!is_iterable($entries)) {
                throw new WordPressConfigurationException(sprintf('The recurring command catalog of %s cannot be read; no recurring command runs on WordPress yet, so the compile stops here.', $this->component));
            }

            foreach ($entries as $entry) {
                if (!$entry instanceof Definition) {
                    throw new WordPressConfigurationException(sprintf('An entry of the recurring command catalog of %s cannot be read; no recurring command runs on WordPress yet, so the compile stops here.', $this->component));
                }

                $commands[] = (new RecurringCommandDeclaration(...array_values($entry->getArguments())))->commandClass;
            }
        }

        $commands = array_values(array_unique($commands));

        if ($commands !== []) {
            throw new WordPressConfigurationException(sprintf('No recurring command runs on WordPress yet; the messenger of %s declares #[RecurringCommand] on: %s.', $this->component, implode(', ', $commands)));
        }
    }

    /**
     * @return array<string, string> the failure transport of each host transport, by host transport name
     */
    private function checkTransports(ContainerBuilder $container): array
    {
        $receivers = [];

        foreach (array_keys($container->findTaggedServiceIds('messenger.receiver')) as $id) {
            if (str_starts_with($id, self::TRANSPORT_PREFIX)) {
                $receivers[] = substr($id, \strlen(self::TRANSPORT_PREFIX));
            }
        }

        if ($receivers === []) {
            return [];
        }

        $metadata = $container->hasParameter(MessengerConfigurator::TRANSPORTS_PARAMETER) ? $container->getParameter(MessengerConfigurator::TRANSPORTS_PARAMETER) : null;

        if (!\is_array($metadata)) {
            throw $this->misconfigured(sprintf('the transports parameter "%s" cannot be read, so no transport can be checked', MessengerConfigurator::TRANSPORTS_PARAMETER));
        }

        $hosts = [];

        foreach (array_values(array_unique([...$receivers, ...array_map(strval(...), array_keys($metadata))])) as $name) {
            if (!\is_array($metadata[$name] ?? null)) {
                throw $this->misconfigured(sprintf('the transport "%s" has no entry in "%s"', $name, MessengerConfigurator::TRANSPORTS_PARAMETER));
            }

            $dsn = $this->dsn($container, $name);

            if (str_starts_with($dsn, WpFailureTransportFactory::SCHEME) && WpFailureTransportFactory::table($dsn) !== $this->failureTable) {
                throw $this->misconfigured(sprintf('the failure transport "%s" uses the table "%s", not WpPluginOptions::$failureTable (%s)', $name, WpFailureTransportFactory::table($dsn), $this->failureTable ?? 'null'));
            }

            if (!str_starts_with($dsn, WpActionSchedulerTransportFactory::SCHEME)) {
                continue;
            }

            $failure = \is_string($metadata[$name]['failure_transport'] ?? null) ? $metadata[$name]['failure_transport'] : null;

            if ($failure === null) {
                throw $this->misconfigured(sprintf('the transport "%s" has no failure transport', $name));
            }

            $failureDsn = $this->dsn($container, $failure);

            if (!str_starts_with($failureDsn, WpFailureTransportFactory::SCHEME)) {
                throw $this->misconfigured(sprintf('the failure transport "%s" of "%s" is "%s", not a durable wp-failure:// transport', $failure, $name, strtok($failureDsn, '?') ?: $failureDsn));
            }

            $hosts[$name] = $failure;
        }

        return $hosts;
    }

    /**
     * The DSN of a transport the framework registered: the first argument of
     * its factory definition. A transport whose DSN cannot be read fails the
     * compile, so a host transport is never taken for another kind.
     */
    private function dsn(ContainerBuilder $container, string $name): string
    {
        $id = self::TRANSPORT_PREFIX . $name;

        if (!$container->hasDefinition($id)) {
            throw $this->misconfigured(sprintf('the transport "%s" has no definition "%s"', $name, $id));
        }

        $dsn = $container->getDefinition($id)->getArguments()[0] ?? null;

        if (!\is_string($dsn) || $dsn === '') {
            throw $this->misconfigured(sprintf('the DSN of the transport "%s" cannot be read from "%s"', $name, $id));
        }

        return $dsn;
    }

    private function insertMiddleware(ContainerBuilder $container): void
    {
        $container->register('messenger.middleware.' . WpUserContextMiddleware::ID, WpUserContextMiddleware::class);

        foreach (array_keys($container->findTaggedServiceIds('messenger.bus')) as $bus) {
            $parameter = $bus . '.middleware';

            if (!$container->hasParameter($parameter) || !\is_array($middleware = $container->getParameter($parameter))) {
                continue;
            }

            $ids = array_map(static fn (mixed $entry): mixed => \is_array($entry) ? ($entry['id'] ?? null) : null, $middleware);

            if (\in_array(WpUserContextMiddleware::ID, $ids, true)) {
                continue;
            }

            $position = array_search('send_message', $ids, true);
            $after = array_search('failed_message_processing_middleware', $ids, true);

            if ($position === false || $after === false || $after > $position) {
                throw new WordPressConfigurationException(sprintf('The bus "%s" has no send_message after failed_message_processing_middleware; the user context middleware has no place.', $bus));
            }

            array_splice($middleware, (int) $position, 0, [['id' => WpUserContextMiddleware::ID]]);
            $container->setParameter($parameter, $middleware);
        }
    }

    private function misconfigured(string $missing): WordPressConfigurationException
    {
        return new WordPressConfigurationException(sprintf(
            "The messenger of %s cannot run on WordPress: %s. Declare the failure transport in MessengerOptions and create its table in the schema step:\n"
            . "    transports: ['async' => new TransportOptions('wp-action-scheduler://default'), 'failed' => new TransportOptions('wp-failure://default?table=%s')], failureTransport: 'failed'\n"
            . "    WpPluginOptions(failureTable: true), whose table is %s; dbDelta(WpFailureTable::createSql(\$wpdb, '%s'))",
            $this->component,
            $missing,
            $this->failureTable ?? '<table prefix>messenger_failures',
            $this->failureTable ?? '<table prefix>messenger_failures',
            $this->failureTable ?? '<table prefix>messenger_failures',
        ));
    }
}
