<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Bus\DependencyInjection;

use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\DependencyInjection\DurableFailureTransports;
use Middag\Framework\Bus\DependencyInjection\MessengerTopology;
use Middag\Framework\Bus\DependencyInjection\RecurringCommandPass;
use Middag\Framework\Bus\DependencyInjection\TransportDeclaration;
use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use Middag\Framework\Bus\Transport\DurableFailureTransportFactoryInterface;
use Middag\Framework\Kernel\StartErrors;
use Middag\Framework\Privacy\StoredMessagesPlace;
use Middag\WordPress\Bus\WpActionSchedulerTransportFactory;
use Middag\WordPress\Bus\WpFailureRoute;
use Middag\WordPress\Bus\WpFailureTransportFactory;
use Middag\WordPress\Bus\WpMessengerHooks;
use Middag\WordPress\Bus\WpMessengerTask;
use Middag\WordPress\Bus\WpRecurringProjection;
use Middag\WordPress\Bus\WpRecurringScheduler;
use Middag\WordPress\Bus\WpScheduledCommand;
use Middag\WordPress\Bus\WpStoredMessages;
use Middag\WordPress\Bus\WpUserContextMiddleware;
use Middag\WordPress\Exception\WordPressConfigurationException;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The compile checks and wiring of the messenger on WordPress (WP-010,
 * rules 11, 18, 27 and 31). It runs after the framework's recurring pass and
 * before Symfony's `MessengerPass`, and it:
 *
 * - refuses a `scheduler.task` tag: no process consumes a Symfony schedule on
 *   WordPress;
 * - refuses a host transport whose failure transport is missing or not
 *   durable by the framework's {@see DurableFailureTransportFactoryInterface}
 *   (in memory and synchronous are not), and a `wp-failure://` transport on
 *   another table than `WpPluginOptions::$failureTable`;
 * - inserts {@see WpUserContextMiddleware} into every bus between
 *   `failed_message_processing_middleware` and `send_message`, through the
 *   framework's extension point;
 * - plans the recurring declarations ({@see WpRecurringProjection}), read
 *   through the framework's compile-time reader, so a declaration WordPress
 *   cannot run fails the cold build, and compiles the plan into the scheduler.
 *
 * @internal
 */
final readonly class WpMessengerPass implements CompilerPassInterface
{
    public const int PRIORITY = 9;

    private const string TRANSPORT_PREFIX = 'messenger.transport.';

    private const string SCHEDULER_PREFIX = 'scheduler_';

    /** The arguments of {@see WpMessengerHooks} the plan replaces. */
    private const int HOOKS_SCHEDULER = 6;

    private const int HOOKS_NEEDS_ACTION_SCHEDULER = 7;

    /** A scheme the compile reads, followed by `://`. */
    private const string LITERAL_SCHEME = '#^[a-z][a-z0-9+.-]*://#';

    public function __construct(
        private string $component,
        private ?string $failureTable,
    ) {}

    public function process(ContainerBuilder $container): void
    {
        $errors = StartErrors::of($container);
        $tasks = array_keys($container->findTaggedServiceIds('scheduler.task'));

        if ($tasks !== []) {
            // The pass of Symfony that reads the tag must not stop the compile first.
            foreach ($tasks as $id) {
                $container->getDefinition($id)->clearTag('scheduler.task');
            }

            $errors->add(new WordPressConfigurationException(sprintf('No process consumes a Symfony schedule on WordPress; declare #[RecurringCommand] instead of #[AsCronTask] or #[AsPeriodicTask] on: %s.', implode(', ', $tasks))));
        }

        $hostTransports = $this->checkTransports($container, $errors);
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

        if ($hostTransports !== [] || $this->failureTable !== null) {
            $container->register(WpStoredMessages::class, WpStoredMessages::class)
                ->setArguments([$this->component, $this->failureTable, new Reference(CommandSerializer::class)]);
            StoredMessagesPlace::register($container, new Reference(WpStoredMessages::class));
        }

        try {
            $this->compilePlan($container);
        } catch (WordPressConfigurationException $exception) {
            $errors->add($exception);
        }

        $errors->settle();
    }

    /**
     * The transports of the composition, through the framework's
     * compile-time reader, checked so a host transport is never taken for
     * another kind: every `messenger.transport.<name>` receiver is in the
     * topology, every DSN is a literal the compile can read.
     *
     * @return array<string, string> the failure transport of each host transport, by host transport name
     */
    private function checkTransports(ContainerBuilder $container, StartErrors $errors): array
    {
        $declarations = [];

        foreach (MessengerTopology::fromContainer($container) as $declaration) {
            $declarations[$declaration->name] = $declaration;
        }

        foreach (array_keys($container->findTaggedServiceIds('messenger.receiver')) as $id) {
            // The scheduler's own receivers (`scheduler_<name>`) are not
            // transports of the composition, as the topology reader skips them.
            if (str_starts_with($id, self::TRANSPORT_PREFIX . self::SCHEDULER_PREFIX)) {
                continue;
            }

            if (str_starts_with($id, self::TRANSPORT_PREFIX) && !isset($declarations[$name = substr($id, \strlen(self::TRANSPORT_PREFIX))])) {
                $errors->add($this->misconfigured(sprintf('the transport "%s" is not in the messenger topology the compile reads', $name)));
            }
        }

        $hosts = [];

        foreach ($declarations as $name => $declaration) {
            try {
                $failure = $this->failureOf($container, $declarations, $declaration);
            } catch (WordPressConfigurationException $exception) {
                $errors->add($exception);

                continue;
            }

            if ($failure !== null) {
                $hosts[$name] = $failure;
            }
        }

        return $hosts;
    }

    /**
     * The failure transport of a transport of Action Scheduler, checked; null
     * for any other transport.
     *
     * @param array<string, TransportDeclaration> $declarations
     */
    private function failureOf(ContainerBuilder $container, array $declarations, TransportDeclaration $declaration): ?string
    {
        $name = $declaration->name;
        $dsn = $this->dsn($declaration);

        if (str_starts_with($dsn, WpFailureTransportFactory::SCHEME) && WpFailureTransportFactory::table($dsn) !== $this->failureTable) {
            throw $this->misconfigured(sprintf('the failure transport "%s" uses the table "%s", not WpPluginOptions::$failureTable (%s)', $name, WpFailureTransportFactory::table($dsn), $this->failureTable ?? 'null'));
        }

        if (!str_starts_with($dsn, WpActionSchedulerTransportFactory::SCHEME)) {
            return null;
        }

        $failure = $declaration->failureTransport;

        if ($failure === null) {
            throw $this->misconfigured(sprintf('the transport "%s" has no failure transport', $name));
        }

        if (!isset($declarations[$failure])) {
            throw $this->misconfigured(sprintf('the failure transport "%s" of "%s" is not in the messenger topology', $failure, $name));
        }

        $failureDsn = $this->dsn($declarations[$failure]);

        if (!DurableFailureTransports::isDurable($container, $failureDsn)) {
            throw $this->misconfigured(sprintf('the failure transport "%s" of "%s" is %s, not a durable failure transport (durable schemes here: %s)', $failure, $name, $this->scheme($failureDsn), implode(', ', DurableFailureTransports::schemes($container)) ?: 'none'));
        }

        return $failure;
    }

    /**
     * A DSN whose scheme the compile can read: the scheme decides whether the
     * transport is a host one, so it is literal. A placeholder after it
     * (`redis://%env(QUEUE_AUTH)%@host`) stays a placeholder until run time,
     * so a credential never has to be written into the DSN, and with it into
     * the dumped container.
     */
    private function dsn(TransportDeclaration $declaration): string
    {
        if ($declaration->dsn === '') {
            throw $this->misconfigured(sprintf('the DSN of the transport "%s" cannot be read', $declaration->name));
        }

        if (preg_match(self::LITERAL_SCHEME, $declaration->dsn) !== 1) {
            throw $this->misconfigured(sprintf('the DSN of the transport "%s" does not start with a literal scheme; a placeholder may follow the scheme, never replace it', $declaration->name));
        }

        return $declaration->dsn;
    }

    /**
     * The scheme of a DSN, and nothing after it, for an error message: the
     * rest may carry a credential.
     */
    private function scheme(string $dsn): string
    {
        return preg_match('#^([a-z][a-z0-9+.-]*)://#', $dsn, $match) === 1 ? $match[1] . '://' : 'unnamed';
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

    /**
     * Plans the declarations the framework's reader returns and compiles the
     * plan into the scheduler and the hooks. A `#[RecurringCommand]` tag the
     * reader does not return fails the compile: a declaration outside the
     * plan would never run.
     */
    private function compilePlan(ContainerBuilder $container): void
    {
        $declarations = RecurringCommandCatalog::declarationsFrom($container);
        $planned = array_map(static fn (RecurringCommandDeclaration $declaration): string => $declaration->commandClass, $declarations);
        $missing = [];

        foreach (array_keys($container->findTaggedResourceIds(RecurringCommandPass::TAG)) as $id) {
            $class = $container->hasDefinition($id) ? ($container->getDefinition($id)->getClass() ?? $id) : $id;

            if (!\in_array($class, $planned, true)) {
                $missing[] = $class;
            }
        }

        if ($missing !== []) {
            throw new WordPressConfigurationException(sprintf("The recurring commands of %s are not in the framework's catalog, so none would run: %s.", $this->component, implode(', ', array_values(array_unique($missing)))));
        }

        $plan = WpRecurringProjection::plan(new RecurringCommandCatalog($declarations), $this->component);

        if (!$container->hasDefinition(WpMessengerHooks::class)) {
            return;
        }

        $hooks = $container->getDefinition(WpMessengerHooks::class);

        if ($plan === []) {
            $hooks->replaceArgument(self::HOOKS_SCHEDULER, null);

            return;
        }

        $container->getDefinition(WpRecurringScheduler::class)->replaceArgument(1, array_map(static fn (WpScheduledCommand $command): array => $command->toArray(), $plan));

        foreach ($plan as $command) {
            if ($command->target->needsActionScheduler()) {
                $hooks->replaceArgument(self::HOOKS_NEEDS_ACTION_SCHEDULER, $command->commandClass);

                break;
            }
        }
    }

    private function misconfigured(string $missing): WordPressConfigurationException
    {
        return new WordPressConfigurationException(sprintf(
            'The messenger of %s cannot run on WordPress: %s. Declare a durable failure transport in MessengerOptions: the table one, created in the schema step, or one whose factory implements ' . DurableFailureTransportFactoryInterface::class . ":\n"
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
