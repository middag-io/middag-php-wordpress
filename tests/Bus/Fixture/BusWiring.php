<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Bus\Fixture;

use Middag\Framework\Bus\Command\CommandSerializer;
use Middag\Framework\Bus\Conformance\ConformanceCommand;
use Middag\Framework\Bus\Conformance\ConformanceCommandHandler;
use Middag\Framework\Bus\MessageBusFactory;
use Middag\Framework\Bus\Worker\WorkerFactory;
use Middag\WordPress\Bus\WpActionSchedulerTransport;
use Middag\WordPress\Bus\WpFailureRoute;
use Middag\WordPress\Bus\WpFailureTransport;
use Middag\WordPress\Bus\WpMessengerTask;
use Middag\WordPress\Bus\WpUserContextMiddleware;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\EventListener\AddErrorDetailsStampListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\TransportInterface;
use wpdb;

/**
 * The messenger of a plugin without a container, for the task, the receiver
 * and the middleware tests: the framework's bus stack with the user context
 * middleware in its place, the official retry and failure listeners, a host
 * queue the retry listener sends to, an in-memory failure transport and a
 * worker factory.
 *
 * @internal
 */
final readonly class BusWiring
{
    public const string TRANSPORT = 'async';

    public const string FAILURE_TABLE = 'test_messenger_failures';

    public EventDispatcher $dispatcher;

    public InMemoryTransport $failure;

    public MultiplierRetryStrategy $retry;

    public WorkerFactory $factory;

    public MessageBus $bus;

    public RecordingLogger $logger;

    public wpdb $failureDb;

    public CommandSerializer $serializer;

    public function __construct(public TransportInterface $hostQueue = new InMemoryTransport(), ?TransportInterface $failure = null, ?wpdb $failureDb = null)
    {
        ConformanceCommandHandler::reset();
        unset($GLOBALS['__wp_test_set_user']);
        $this->dispatcher = new EventDispatcher();
        $this->failure = $failure instanceof InMemoryTransport ? $failure : new InMemoryTransport();
        $failureTransport = $failure ?? $this->failure;
        $this->retry = new MultiplierRetryStrategy(3, 600_000, 1, 0, 0.0);
        $this->logger = new RecordingLogger();
        $this->serializer = new CommandSerializer();
        $this->failureDb = $failureDb ?? new RecordingWpdb();

        $hostQueue = $this->hostQueue;
        $senders = new ServiceLocator([self::TRANSPORT => static fn (): TransportInterface => $hostQueue]);
        $this->dispatcher->addSubscriber(new AddErrorDetailsStampListener());
        $this->dispatcher->addSubscriber(new SendFailedMessageForRetryListener($senders, new ServiceLocator([self::TRANSPORT => fn (): MultiplierRetryStrategy => $this->retry]), $this->logger));
        $this->dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(
            new ServiceLocator([self::TRANSPORT => static fn (): TransportInterface => $failureTransport]),
            $this->logger,
            [self::TRANSPORT => 'failed'],
        ));

        $this->bus = (new MessageBusFactory())->create(
            new HandlersLocator([ConformanceCommand::class => [new HandlerDescriptor(new ConformanceCommandHandler())]]),
            new SendersLocator([], $senders),
            $this->dispatcher,
            [new WpUserContextMiddleware()],
        );
        $this->factory = new WorkerFactory($this->dispatcher, $this->bus, null, null, $this->logger);
    }

    public function task(): WpMessengerTask
    {
        return new WpMessengerTask($this->factory, $this->serializer, $this->logger, [self::TRANSPORT], $this->route());
    }

    /**
     * The way to the plugin's failure table, over a recording `wpdb`.
     */
    public function route(?RetryStrategyInterface $strategy = null): WpFailureRoute
    {
        $table = new WpFailureTransport($this->failureDb, self::FAILURE_TABLE, $this->serializer, $this->logger);

        return new WpFailureRoute(new ServiceLocator([self::TRANSPORT => static fn (): WpFailureTransport => $table]), $this->serializer, $this->logger, strategies: $strategy instanceof RetryStrategyInterface ? new ServiceLocator([self::TRANSPORT => static fn (): RetryStrategyInterface => $strategy]) : null);
    }

    /**
     * The rows the failure table received, in order.
     *
     * @return list<array<string, mixed>>
     */
    public function keptRows(): array
    {
        $rows = [];

        $calls = $this->failureDb instanceof RecordingWpdb ? $this->failureDb->writes : [];

        foreach ($calls as $call) {
            if ($call['method'] === 'insert' && \is_array($call['args'][1] ?? null)) {
                $rows[] = $call['args'][1];
            }
        }

        return $rows;
    }

    /**
     * The argument the transport writes for an envelope.
     *
     * @return array<string, mixed>
     */
    public function argument(Envelope $envelope, string $origin = WpActionSchedulerTransport::ORIGIN_ACTION_SCHEDULER): array
    {
        $encoded = $this->serializer->encode($envelope);

        return [
            'id' => bin2hex(random_bytes(8)),
            'origin' => $origin,
            'body' => $encoded['body'],
            'headers' => $encoded['headers'],
            'transport' => self::TRANSPORT,
            'redelivery' => 0,
        ];
    }
}
