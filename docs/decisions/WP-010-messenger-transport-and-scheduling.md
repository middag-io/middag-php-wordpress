---
title: 'Messenger on WordPress: an Action Scheduler transport with a WP-Cron fallback, a one-envelope task over the Symfony Worker, a durable failure transport, and recurring commands projected to Action Scheduler and WP-Cron'
status: accepted
date: 2026-12-04
last-updated: 2026-12-06
lang: en
domains: [wordpress, bus, scheduler, tasks]
deciders: [leadership]
decision: 'WordPress sends queued messages through WpActionSchedulerTransport (a Symfony TransportInterface that honours DelayStamp, over Action Scheduler, with WP-Cron single events as the fallback), runs each one in WpMessengerTask, which drives the Symfony Worker over a one-envelope receiver with the official retry and failure listeners and never rethrows except when the retry or failure send fails or the product cannot boot, redelivers what a fatal error, a plumbing failure or a failed boot left behind, keeps failed messages in WpFailureTransport (a ListableReceiverInterface over a table the consumer creates) read by Symfony''s messenger:failed commands, and projects #[RecurringCommand] to Action Scheduler and WP-Cron, refusing at compile what they cannot express.'
related: [middag-php-framework:FW-008, middag-php-framework:FW-001, middag-php-framework:FW-010, middag-php-framework:FW-015, middag-php-framework:FW-016, middag-php-framework:FW-020, middag-php-framework:FW-022, middag-php-framework:FW-024, middag-php-moodle:MDL-027, WP-008, WP-009, WP-011, WP-012]
enforced_by:
  mdgstan: []
  docs: []
---

# WP-010: Messenger on WordPress: an Action Scheduler transport with a WP-Cron fallback, a one-envelope task over the Symfony Worker, a durable failure transport, and recurring commands projected to Action Scheduler and WP-Cron

## Context

FW-008 gives every host the same Messenger model: one bus, routing by `#[AsMessage(transport:)]`, the Symfony `Worker` built by `WorkerFactory`, the official retry and failure listeners, and `#[RecurringCommand]` read through `RecurringCommandCatalog`. A host plugs in with a transport (over Action Scheduler on WordPress, with WP-Cron as the fallback for single actions), a receiver per delivery and a task base. A host task never rethrows, except when the retry or failure send fails and when the host cannot boot the product. This record fixes those parts for WordPress.

What the adapter holds before this record:

- **A second jobs API beside the bus.** `Cron\Contract\JobSchedulerInterface::enqueue(string $hook, array $args = []): bool` (`src/Cron/Contract/JobSchedulerInterface.php:43`), `Cron\JobScheduler::make()` (`src/Cron/JobScheduler.php:36`), `ActionSchedulerDriver` (`src/Cron/ActionSchedulerDriver.php:37-46`) and `WpCronDriver` (`src/Cron/WpCronDriver.php:37`) enqueue a hook with positional arguments, with no envelope, no retry and no failure transport.
- **No transport.** No class implements `TransportInterface`, `SenderInterface` or `ReceiverInterface`.
- **A handler that takes the whole container.** `Cron\CronHandler::dispatch(ContainerInterface $container, string $serviceClass, string $method): Closure` (`src/Cron/CronHandler.php:35`) resolves a service by id and logs only `$throwable->getMessage()` (`:52-53`).
- **A cron registrar that schedules a hook.** `Cron\CronRegistrar` (`src/Cron/CronRegistrar.php:39-105`) adds a callback to a hook and schedules it with `wp_schedule_event`. It schedules no command.

Facts that shape the design (WordPress 6.9.4; Action Scheduler 3.9.3, paths relative to the package):

- **Action Scheduler is a separate package**, loaded by whichever plugin includes it first: `action-scheduler.php` registers each bundled copy on `plugins_loaded` priority 0 and initialises the highest version on priority 1 (`action-scheduler.php:33-38`). The include belongs in the plugin's main file.
- **The procedural API is not ready until `init`.** The `as_*` functions return 0 before the data store is initialised (`functions.php:19-23`, `classes/abstracts/ActionScheduler.php:270-281`); the store initialises on `init` priority 1 (`:199-236`).
- **An action carries JSON arguments, at most 8000 characters** (`classes/data-stores/ActionScheduler_DBStore.php:110-115`, `classes/schema/ActionScheduler_StoreSchema.php:75`, `classes/abstracts/ActionScheduler_Store.php:374-378`), and runs as `do_action_ref_array( $hook, array_values( $args ) )`, which throws when the hook has no callback (`classes/actions/ActionScheduler_Action.php:73-87`).
- **A failed action is not retried by Action Scheduler, and it fails in three ways.** A throw is caught, the action marked `failed` and `action_scheduler_failed_execution( $action_id, $e, $context )` fired (`classes/abstracts/ActionScheduler_Abstract_QueueRunner.php:106-110`, `:133-143`). A fatal error is caught on shutdown by `ActionScheduler_FatalErrorMonitor::handle_unexpected_shutdown()`, which marks the action `failed` at once and fires `action_scheduler_unexpected_shutdown( $action_id, $error )` (`classes/ActionScheduler_FatalErrorMonitor.php:84-95`); the cleaner then never sees it `in-progress`. A run that stays `in-progress` past the failure period (300 seconds, filter `action_scheduler_failure_period`) is marked `failed` by the cleaner, which fires `action_scheduler_failed_action( $action_id, $timeout )` (`classes/ActionScheduler_QueueCleaner.php:207-228`). When the product failed to boot in the runner's request, none of the adapter's hooks are attached.
- **The queue runner** is the WP-Cron hook `action_scheduler_run_queue` (`classes/ActionScheduler_QueueRunner.php:7-9`), and fires `action_scheduler_before_process_queue` before each batch (`:151`).
- **A cron action is evaluated in UTC** with the bundled `CronExpression::factory()`, five fields or six macros, no seconds, no hashed form, no jitter (`classes/ActionScheduler_ActionFactory.php:193-202`, `functions.php:489-497`, `lib/cron-expression/CronExpression.php:60-65`).
- **WP-Cron drops duplicates and unschedules before it runs.** `wp_schedule_single_event()` drops an event whose hook and arguments match one scheduled within ten minutes (`wp-includes/cron.php:117-140`). `wp-cron.php` unschedules a single event (`wp-cron.php:156`) before it runs the hook (`:191`), so an event whose run dies is gone. WP-Cron fires at most once a minute (`WP_CRON_LOCK_TIMEOUT`, `wp-includes/default-constants.php:398-399`) and a site can switch the spawn off with `DISABLE_WP_CRON`.
- **Several plugins share the process.** Each has its own container (FW-016, FW-022). Every hook, group, option and interval this record names is derived from `HostComponentContextInterface::componentName()`.

## Decision

### Transport

1. `Middag\WordPress\Bus\WpActionSchedulerTransportFactory` (`final class`, `@api`) implements Symfony's `TransportFactoryInterface` for the DSN `wp-action-scheduler://default`:

   ```php
   public function supports(string $dsn, array $options): bool;
   public function createTransport(string $dsn, array $options, SerializerInterface $serializer): TransportInterface;
   ```

   It is built with the component name (`__construct(string $component)`), from which the hook and the group derive. It reads the transport name from `$options['transport_name']`, the key FrameworkBundle sets (`DoctrineTransportFactory.php:39` on 7.4, `:41-42` on 8.1). A DSN other than exactly `wp-action-scheduler://default` (another host, a path, a query, credentials), a missing name, a name outside `^[a-z][a-z0-9_-]{0,39}$` or any other option throws `WordPressConfigurationException`. `WpBootstrap::configure()` registers the factory, tagged `messenger.transport_factory` by autoconfiguration (FW-008). The consumer declares the transport in `MessengerOptions` (WP-011 shows it).
2. `Middag\WordPress\Bus\WpActionSchedulerTransport` (`final class`, `@api`) implements `TransportInterface`:

   ```php
   public function __construct(string $name, string $hook, string $group, SerializerInterface $serializer, ?bool $actionScheduler = null);   // the last argument is @internal: it forces a path, for tests
   public function send(Envelope $envelope): Envelope;
   public function get(): iterable;                    // always []
   public function ack(Envelope $envelope): void;      // no-op
   public function reject(Envelope $envelope): void;   // no-op
   ```

   The hook is `<component>_messenger_envelope` and the group is `<component>`. The host pushes each action to the hook; no `Worker` polls the registered transport. The `Worker` of a delivery receives the one-envelope receiver of rule 9, registered under the same transport name.
3. `send()` does, in order, and schedules nothing when a step throws:
   1. calls `$serializer->encode($envelope)`: a message that is not a `CommandInterface` is refused by `CommandSerializer` (FW-008);
   2. validates the `UserContextStamp` with the transport rule of rule 11;
   3. builds the one argument `array{id: string, origin: string, body: string, headers: array<string, string>, transport: string, redelivery: int}` (`id` is `bin2hex(random_bytes(8))`, `origin` is `action-scheduler` or `wp-cron`, set by the path of step 4 or 5 that schedules it, `redelivery` is 0) and throws `WpTransportException` when `strlen(wp_json_encode([$argument]))` is above 8000, naming the message class and the length;
   4. **Action Scheduler path**, when `ActionSchedulerRequirement::isLoaded()`: throws `WpTransportException` unless `ActionScheduler::is_initialized()` (a send before `init` priority 1 is refused, never returned as 0); with a `DelayStamp` above zero calls `as_schedule_single_action(time() + (int) ceil($delayMs / 1000), $hook, [$argument], $group)`, otherwise `as_enqueue_async_action($hook, [$argument], $group)`; a 0 return or a throw becomes `WpTransportException` with the cause as `previous`;
   5. **WP-Cron fallback**, when Action Scheduler is not loaded: checks the length of the lease argument (step 3), calls `wp_schedule_single_event(time() + $delaySeconds, $hook, [$argument], true)` and, in the same call, schedules the lease of rule 6: the same argument with `redelivery` 1 and a `lease` token (8 random hex characters), at `time() + $delaySeconds + WpRedelivery::leaseDelay(0)` (300 seconds). A `WP_Error` from either becomes `WpTransportException` and the first event is unscheduled. The random `id` makes every message unique and the token every lease, so the ten-minute duplicate rule never merges two messages or two leases.
   6. returns the envelope with a `TransportMessageIdStamp` holding the action id, or the argument `id` on the fallback.
4. The effective delay is the delay rounded up to the next queue run, every minute on both paths. A site with `DISABLE_WP_CRON` runs WP-Cron from a system cron, or the queue with `wp action-scheduler run`.
5. The transport serializes with `CommandSerializer` only (FW-008). No code in the adapter calls `serialize()` or `unserialize()`, and the adapter defines no handler retry strategy, no attempt counter and no stamp of its own: attempts of a handler are Symfony's `RedeliveryStamp`. The `redelivery` integer of the argument belongs to the plumbing cases of rule 12 and sets a delay only.

### The task

6. `Middag\WordPress\Bus\WpMessengerTask` (`final readonly class`, `@api`) is the host task base: a container service, `__construct(WorkerFactory $factory, SerializerInterface $serializer, ?LoggerInterface $logger, array $transports)` (the container `LoggerInterface` of WP-009, the fallback logger when none is bound; `$transports` the names of the product's host transports, set by `WpMessengerPass`), invoked as `public function __invoke(array $argument): void`. `Middag\WordPress\Bus\WpMessengerHooks` (`final class`, `@api`, a `middag.host_entry` service that the base kernel registers at boot step 7, WP-011) attaches it to the hook on every request:

   ```php
   public function __construct(
       string $component,
       Closure $task,                          // service closure of WpMessengerTask
       Closure $redelivery,                    // service closure of WpRedelivery
       ?Closure $scheduler = null,             // service closure of WpRecurringScheduler; null without a recurring declaration
       ?string $needsActionScheduler = null,   // the command class that needs Action Scheduler, or null
   );
   public function register(): void;   // asserts Action Scheduler (rule 30), then attaches the task, the redelivery hooks and the scheduler
   public function run(mixed $argument = null): void;   // the callback of the task hook
   public static function hookFor(string $component): string;
   public function hook(): string;     // <component>_messenger_envelope
   ```

   `WpBootstrap::configure()` defines it with `ServiceClosureArgument`s and `WpMessengerPass` sets the last two arguments from the compiled plan.

   The closures build the task, the redelivery and the scheduler only when a hook fires, so a request that runs no queue builds none of them.

   **The WP-Cron lease is kept by the hook callback, not by the task.** `register()` attaches one callback to the hook, which reads the `origin` that `send()` marked in the argument, never the path of the current request: an argument with `origin` `wp-cron` goes through `Middag\WordPress\Bus\WpCronLease` (`final`, `@internal`, built with `new` and the component name, no container), which calls the task closure itself; any other argument goes to the task. A message sent through WP-Cron therefore keeps its lease after Action Scheduler is loaded:

   ```php
   public function __construct(string $component, Closure $task, ?LoggerInterface $logger = null);   // $task: the service closure of WpMessengerTask; the fallback logger when null
   public function __invoke(array $argument): void;
   public static function leaseOf(array $argument): array;                     // the next attempt: redelivery + 1 and a new lease token
   public static function hasPendingLease(string $hook, string $id): bool;   // reads _get_cron_array(), no container
   public static function rescheduleAfterFailedBoot(string $component, array $argument): void;   // WP-011's failed-boot callback, no container
   ```

   `__invoke()` does, in order, before the task is built:
   1. **Once per id and process.** It keeps, in an instance field, the `id` of every argument it ran. An argument whose `id` already ran in this process returns at once. `wp-cron.php` walks a copy of the due events (`wp-cron.php:122-191`), so a lease that was due in the same cron run as its original still fires after the original removed it; this check is what keeps it from running the message twice.
   2. **Renew the lease.** It schedules the lease of the next attempt (`leaseOf()`: the same argument with `redelivery + 1` and a new `lease` token, at `time() + WpRedelivery::leaseDelay($redelivery)`, rule 12) and unschedules every other pending lease of the same `id` (`wp_unschedule_event()`, `wp-includes/cron.php:462`). When scheduling the lease returns a `WP_Error`, it logs at `critical` with the transport name and the `id` and returns: the task does not run, and the message is not lost only if a previous lease is still pending. From here on a death at any point leaves at least one lease. Between the removal of the event by `wp-cron.php` (`wp-cron.php:156`) and this step a death of the process loses the message unless the lease of `send()` or of a previous attempt is still pending: that window is the residual loss of the fallback (Deliberate exceptions).
   3. Builds the task through the closure and calls it (rule 8). When the task returns without rethrowing, it unschedules the lease of step 2. When the task rethrows, or the process dies, the lease stays and redelivers the message.
   A lease event runs exactly like the original; it is the next attempt.
7. The task is a system callback (WP-008): it reads the argument the host passes from its own store, no request input and no current user, and it runs no `AccessGate::decide()`.
8. `__invoke()` does, in order:
   1. **Lease, WP-Cron path only.** The lease was renewed by `WpCronLease` before the task was built (rule 6); the task itself schedules nothing on WP-Cron.
   2. A malformed argument (a missing key, a non-string `id` or `body`, headers that are not strings, a `transport` name that is not one of `$transports`) is a row problem: the task logs it at `error` with the transport name and no payload, and completes.
   3. It decodes `body` and `headers` with `CommandSerializer::decode()`. A decode failure is a row problem: the same log, no rethrow, no Worker (FW-008).
   4. It builds `WpActionReceiver` (rule 9) over the one decoded row and runs `WorkerFactory::run(['<transport>' => $receiver], new WorkerRunOptions(messageLimit: 1, stopWhenIdle: true))`, keyed by the transport name of the argument, because the retry and failure listeners resolve the sender, the strategy and the failure transport by receiver name. The official listeners are the only retry and failure logic.

   | Outcome | What happens | The task |
   |---|---|---|
   | Handled | `ack()` | completes |
   | `RecoverableMessageHandlingException`, or an exception the strategy accepts | `SendFailedMessageForRetryListener` sends the envelope again through the transport with `DelayStamp` and `RedeliveryStamp`; the Worker acks the original | completes |
   | `UnrecoverableMessageHandlingException` (an invalid user stamp included, rule 11), alone or inside `HandlerFailedException`, an exception the strategy refuses, or `max_retries` spent | `SendFailedMessageToFailureTransportListener` sends it to `WpFailureTransport` | completes |
   | The retry send or the failure send throws | the exception leaves the Worker before `ack()` or `reject()` | rethrows (rule 10) |
   | The product did not boot | the remembered `KernelBootException` (WP-011) | rethrows (rule 10) |

9. `Middag\WordPress\Bus\WpActionReceiver` (`final class`, `@internal`) is the `ReceiverInterface` of a delivery:

   ```php
   public function __construct(string $transport, SerializerInterface $serializer, LoggerInterface $logger, Closure $clock, array $rows);
   // $rows: list<array{args: array<string, mixed>, dueAt: int}>
   public function get(): iterable;                    // each decodable, due row once, with a TransportMessageIdStamp of the argument id
   public function ack(Envelope $envelope): void;      // nothing: the row left when it was yielded
   public function reject(Envelope $envelope): void;   // nothing: the row left when it was yielded
   public function last(): ?Envelope;                  // the last envelope yielded, for the task's critical line
   ```

   It yields only rows with `dueAt` not after `$clock()`, drops an undecodable row itself (logged at `error` with the transport name and no payload), and never throws out of `get()` for a row-level problem. The host removes the action: Action Scheduler completes it, and WP-Cron already removed the event, when the task returns. The framework's receiver kit runs over a test host queue (`tests/Bus/Fixture/ActionQueue`) that hands its due actions to this receiver and completes an action as the host does.
10. **The task never rethrows, except in two cases** (FW-008). When the send to the retry or the failure transport throws, the exception leaves `WorkerFactory::run()` (Symfony's Worker does not acknowledge when a listener throws, `Worker.php:280-291` on 7.4, `:290-301` on 8.1); the task logs it at `critical` with the message class, the transport name and the retry count, and rethrows it. When the product did not boot, the callback that WP-011 attaches in place of the task rethrows the remembered `KernelBootException` on Action Scheduler; the failed-boot boundary already wrote the one `critical` line of the process through the fallback logger, so the callback writes none. On WP-Cron it schedules the message again and returns (rule 12). The callback reads the `origin` of the argument, as the task hook does. Either way the message stays in the host queue and rule 12 redelivers it. Outside these cases the task completes.
11. **The user of a message.** `UserContextStamp` carries `int|string|null` (FW-008, FW-020), and every transport of the adapter keeps it with its type: `42` comes back `42`, `'42'` comes back `'42'` and a UUID comes back the same string, through the host queue, the failure table, a retry and a redelivery. `send()` of both transports (`Middag\WordPress\Bus\WpUserId::assertTransportable()`, `@internal`) accepts an `int` above zero, a string of at most 191 characters of letters, digits and `._:@-` that starts with a letter or a digit, and `null` or no stamp as "no user"; any other value (0, a negative id, whitespace, a control character, a path) throws `WpTransportException` before anything is scheduled or written. On the receiving side `Middag\WordPress\Bus\WpUserContextMiddleware` (`@internal`) acts only on an envelope with a `ReceivedStamp`. A WordPress user is only an `int` above zero: a string id, a UUID or a numeric string included, is not one, and an id for which `get_userdata()` (`wp-includes/pluggable.php:83`) returns false names no user; either throws `UnrecoverableMessageHandlingException`, which the Worker hands to the official failure listener with the stamp unchanged, and no handler runs. A valid id is set with `wp_set_current_user()` (`pluggable.php:27`) before the next middleware, a message with no user runs with user 0, and the previous user is restored in a `finally`. `WpMessengerPass` inserts its id into the `messenger.bus.default.middleware` parameter between `failed_message_processing_middleware` and `send_message`, as FrameworkBundle places its own, before `MessengerPass` reads it (FW-008's extension point for adapters). `send_message` passes a received envelope on, so the middleware runs before every handler. No code dispatches `WorkerMessageFailedEvent` by hand.

### Redelivery

12. Neither host redelivers a failed delivery, so the adapter supplies the host's redelivery for the plumbing failure, the fatal error and the failed boot, and for nothing else. A handler failure never reaches it, because the task never rethrows one. `Middag\WordPress\Bus\WpRedelivery` (`final class`, `@internal`):

    ```php
    public function __construct(string $component, ?LoggerInterface $logger = null);
    public function onFailedExecution(int|string $actionId): void;     // action_scheduler_failed_execution, priority 20
    public function onUnexpectedShutdown(int|string $actionId): void;  // action_scheduler_unexpected_shutdown, priority 20
    public function onFailedAction(int|string $actionId): void;        // action_scheduler_failed_action, priority 20
    public function reconcile(int $limit = 50): int;                   // action_scheduler_before_process_queue
    public static function delay(int $redelivery): int;                // min(60 * 2 ** $redelivery, 86400)
    public static function leaseDelay(int $redelivery): int;           // max(300, delay($redelivery))
    public static function park(string $component): int;               // Kernel::deactivate(), no container
    public static function unpark(string $component): int;             // Kernel::activate(), no container
    ```

    The hooks run at priority 20, after Action Scheduler's own logger.

    - The three hook methods load the action (`ActionScheduler::store()->fetch_action($actionId)`) and return unless its hook is `<component>_messenger_envelope` and its group is `<component>`. They then claim the failed action with one conditional update of its row (`status` from `failed` to the private `middaglib-redeliver`, `last_attempt_gmt` to now) and return unless exactly one row changed, so of the runners that see the same failed id (the WP-Cron runner, the async-request runner and WP-CLI each run `reconcile()`, and a hook can overlap a reconcile in another process) only one goes on. They schedule a copy of the argument with `redelivery + 1` at `time() + $delay`, `$delay = min(60 * 2 ** $redelivery, 86400)`, with `as_schedule_single_action()`, and then delete the failed action from the store, so it is redelivered once. When the schedule fails, the claim goes back to `failed`. Action Scheduler runs only pending actions and its cleaner deletes only finished ones, so it leaves a claimed action alone.
    - `reconcile()` runs in the queue runner's request, after a good boot. It lists at most `$limit` actions of the component's hook and group with status `failed` (`as_get_scheduled_actions()`) and redelivers each the same way. Then, within the same limit, it takes over a claim stamped before the failure period (its runner died between the claim and the delete) with a conditional update of that stamp, and redelivers it: the copy may then exist twice, which rule 14 allows. It covers what the three hooks could not see: an action that failed while the product was inactive or failed to boot, and one whose hook fired before the adapter attached it.
    - On the WP-Cron path the lease of rule 8 is the redelivery: its delay is the same `$delay`, and never less than the failure period. When the product failed to boot, the callback of WP-011 schedules the argument again with `redelivery + 1`, by a function that needs no container, only when `WpCronLease::hasPendingLease()` finds no pending lease of the same `id` (the lease of `send()` is normally still there and is the redelivery); it logs once per process and returns. WP-Cron removed the event before it ran (`wp-cron.php:156`, `:191`).
    - **Inactive plugin.** `Kernel::deactivate()` calls `park()`, which moves the pending WP-Cron events of the component's messenger hook (leases included) from the cron array into the option `<component>_messenger_parked` and unschedules them, so WP-Cron never consumes them without a callback. `Kernel::activate()` calls `unpark()`, which schedules them again with their timestamps and deletes the option: activation is the moment the plugin has its callback again, and no request pays an option read for it.
    - When a schedule returns 0 the redelivery logs at `critical` and leaves the failed action, which the next `reconcile()` tries again. No message is lost while the product can boot.
13. The copy carries the same `body` and `headers`, so the stamps the serializer wrote (including `handled`, which keeps a retry from repeating a handler that already succeeded) travel with it. The count only sets the delay; it is not a retry strategy and no stamp reads it.
14. Delivery is at least once. A run slower than the failure period (300 seconds) is marked failed while it may still run and is redelivered, so a handler can run twice. The same holds on WP-Cron: the cron lock lasts 60 seconds (`WP_CRON_LOCK_TIMEOUT`), so another process can start while a task runs, and a task that runs longer than `max(300, $delay)` sees its lease fire and the message run again. A product whose handlers can run longer sets `action_scheduler_failure_period` above its longest handler, and keeps handlers idempotent.

### The failure transport

15. `Middag\WordPress\Bus\WpFailureTransportFactory` (`final readonly class`, `@api`, `__construct(Closure $wpdb, ?LoggerInterface $logger = null)`, the closure over the runtime `\wpdb` factory of WP-011) implements `TransportFactoryInterface` for the DSN `wp-failure://default?table=<name>`, `<name>` matching `^[a-z][a-z0-9_]{0,40}$` without the `$wpdb->prefix`. It throws `WordPressConfigurationException` for another form of DSN, a missing or invalid `table`, a missing `transport_name` or any other option.
16. `Middag\WordPress\Bus\WpFailureTransport` (`final class`, `@api`) implements `TransportInterface` and `ListableReceiverInterface`:

    ```php
    public function __construct(\wpdb $wpdb, string $table, SerializerInterface $serializer, LoggerInterface $logger, bool $claiming = false, ?Closure $clock = null);
    public function claiming(): self;   // a copy whose find() and all() claim each row they return
    public function send(Envelope $envelope): Envelope;
    public function get(): iterable;
    public function ack(Envelope $envelope): void;
    public function reject(Envelope $envelope): void;
    public function all(?int $limit = null): iterable;
    public function find(mixed $id): ?Envelope;
    ```

    `\wpdb` comes from the runtime factory of WP-011. `send()` refuses a user stamp the transport rule of rule 11 refuses, and inserts one row (`$wpdb->insert()`, `wp-includes/class-wpdb.php:2508`) with the encoded `body` and the `headers` as JSON (`wp_json_encode()`, never a PHP serialization), the original receiver name from `SentToFailureTransportStamp` in `transport`, and `gmdate('Y-m-d H:i:s')` in `created_gmt`, and returns the envelope with a `TransportMessageIdStamp`; a failed insert throws `WpTransportException`, a plumbing failure for rule 10. `all()` yields rows in id order, `find()` takes a numeric id, `ack()` and `reject()` delete the row (`:2769`), and an undecodable row is skipped and logged at `error` with the row id and no payload. The table name is `$wpdb->prefix . $table`, resolved at each call, so `switch_to_blog()` reaches the right table.

    **One runner per failed message.** A row is claimed by one conditional `UPDATE ... SET claim_token = <random>, claimed_until = now + 300 WHERE id = <id> AND claimed_until < now`, which only one runner wins. `get()` returns the oldest row it claims. The `claiming()` copy, which `FailedMessagesConsole` gives Symfony's retry command, claims every row its `find()` and `all()` return and skips a row it cannot claim, so a second retry of the same message finds nothing and a retry of every message skips it. `ack()` and `reject()` of a claimed row delete it only under the token, so a runner whose claim expired deletes nothing. A runner that dies leaves the row to the next one after 300 seconds (`CLAIM_SECONDS`). The claim is not renewed while the retried handler runs, so the bound is one run per claim: a handler that runs longer than `CLAIM_SECONDS` can be claimed and run again by a second retry, and the first runner's `ack()` then deletes nothing. A retried handler stays shorter than `CLAIM_SECONDS`. The listing of `show` and the `remove` command claim nothing.
17. **The table is the consumer's.** `Middag\WordPress\Bus\WpFailureTable` (`final class`, `@api`) holds the definition: `name(\wpdb $wpdb, string $table): string` and `createSql(\wpdb $wpdb, string $table): string`, a `dbDelta()`-formatted statement (`wp-admin/includes/upgrade.php:2907`) with `$wpdb->get_charset_collate()`:

    ```sql
    CREATE TABLE wp_acme_messenger_failures (
      id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
      body longtext NOT NULL,
      headers longtext NOT NULL,
      transport varchar(100) NOT NULL,
      created_gmt datetime NOT NULL,
      claim_token varchar(32) NOT NULL DEFAULT '',
      claimed_until bigint(20) unsigned NOT NULL DEFAULT 0,
      PRIMARY KEY  (id),
      KEY created_gmt (created_gmt)
    ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;
    ```

    **The name is derived, never chosen.** The failure table is `<table prefix>messenger_failures` (`WpFailureTable::forPrefix()`, `WpFailureTable::SUFFIX`): `WpProductOptions` takes `failureTable: true` and exposes the derived name in its `?string $failureTable` property. Every method of `WpFailureTable`, the transport, its factory and `WpMessengerUninstaller` validate a name against `^[a-z][a-z0-9_]{0,22}messenger_failures$`, so no name they accept is a WordPress table (`options`, `users`, `term_taxonomy`, the multisite tables and the old ones of `$wpdb->tables('all')` end otherwise), and the uninstall can never drop one. Two products share the table only when they share a table prefix, as they would share every other table. A table prefix that starts with a digit or an underscore, or that is longer than 23 characters, cannot carry a failure table: the constructor throws.

    Both methods are static and validate the name. `WpSchemaUpgrader::forProduct()` creates the table with `dbDelta()` when `WpProductOptions::$failureTable` is set (WP-012), with the schema, on activation and when the stored schema version is lower. A product with a failure table has a schema version of 1 or more; a product that adds the table raises its schema version.
18. **One registration path.** The consumer declares the failure transport in `MessengerOptions`, with the DSN `wp-failure://default?table=<table prefix>messenger_failures`, and names it in `failureTransport` (FW-008). `WpBootstrap::configure()` registers the two factories, the services of the task, the redelivery, the scheduler, the hooks and the console, and `Middag\WordPress\Bus\DependencyInjection\WpMessengerPass` (`final readonly class`, `@internal`, `__construct(string $component, ?string $failureTable)`, `PassConfig::TYPE_BEFORE_OPTIMIZATION`, priority 9); it declares no transport. The pass throws `WordPressConfigurationException`, naming the transports and the missing piece and printing the `MessengerOptions` snippet and the `dbDelta()` call, when a `wp-action-scheduler://` transport is declared and its failure transport is not a `wp-failure://` one, when the failure transport is `in-memory://` or `sync://`, or when its `table` differs from `WpProductOptions::$failureTable`. `$failureTable` serves the schema step, that check, `WpMessengerUninstaller` and `FailureTableCheck`.
19. **Failed messages are Symfony's commands.** `Middag\WordPress\Bus\FailedMessagesConsole` (`final class`, `@api`, tagged `middag.host_entry`) runs Symfony's `messenger:failed:show`, `messenger:failed:retry` and `messenger:failed:remove` (`FailedMessagesShowCommand`, `FailedMessagesRetryCommand`, `FailedMessagesRemoveCommand`) over the product's container, so a retry runs the message through a Symfony Worker over the failure transport, as on every host:

    ```php
    public function __construct(?string $failureTransport, ContainerInterface $receivers, MessageBusInterface $bus, EventDispatcherInterface $dispatcher, ?LoggerInterface $logger = null);
    public function run(array $argv, OutputInterface $output): int;   // list<string> $argv: show, retry or remove (or the messenger:failed: name) and its arguments
    ```

    It reads the failure transport from `messenger.receiver_locator`, runs the three commands in a console `Application` that rethrows, and gives the retry command the `claiming()` copy of `WpFailureTransport` (rule 16). Symfony's retry of every message is interactive; a non-interactive run (`-n`) names the ids.

    `WpUserContextMiddleware` applies on that Worker too, so a retried message runs as its user.
20. `Middag\WordPress\Bus\FailedMessagesCommandRegistrar` (`final readonly class`, `@api`) registers the WP-CLI command `<root> failed show|retry|remove`, which calls `FailedMessagesConsole::run()`: `__construct(FailedMessagesConsole $console, string $root)`, `commandName(): string`, `register(): bool` (false outside WP-CLI). The command is a system callback (an operator shell). A product that offers the same actions in an admin page writes a user callback that calls `WpCallbackGate::enforce()` on its own named domain action with `['POST']` before it calls the console (WP-008).
21. The library runs no retention. `Middag\WordPress\Bus\WpMessengerUninstaller::uninstall(string $component, ?string $failureTable): void` (`final class`, `@api`, static, needs no container), called by `Kernel::uninstall()` (WP-011), cancels the pending actions of the component's Action Scheduler group, unschedules every WP-Cron event of `<component>_messenger_envelope` and of the hooks `WpRecurringScheduler::isRecurringHook()` accepts (`<component>_recurring_` followed by 8 hex or `reconcile`, so a component named `<component>_recurring` or `<component>_x` keeps its own), deletes the recurring state and parked options and drops `$wpdb->prefix . $failureTable`. Another group, another component's hooks, options and tables survive.
22. `Middag\WordPress\Diagnostics\FailureTableCheck` (`final class`, `@api`, implements `DiagnosticCheckInterface`) reports a missing failure table in the boot report and in `doctor`.

### Recurring commands

23. `Middag\WordPress\Bus\WpRecurringProjection` (`final class`, `@api`) maps the catalog to what WordPress runs, without calling WordPress:

    ```php
    /** @return list<WpScheduledCommand> */
    public static function plan(RecurringCommandCatalog $catalog, string $component, ?Closure $cronProbe = null): array;
    ```

    `WpScheduledCommand` (`final readonly class`, `@api`) holds `hook`, `hash` (the 8 hex of rule 26), `target` (`WpScheduleTarget`, `@api`: `case ActionSchedulerCron = 'action_scheduler_cron'; case ActionSchedulerChain = 'action_scheduler_chain'; case WpCronInterval = 'wp_cron_interval';`), `commandClass`, `cron` (`?string`), `intervalSeconds` (`?int`), `every` (`?string`), `intervalKey` (`?string`) and `fingerprint`, with `toArray()` and `fromArray()` for the compiled container. `$cronProbe` throws when Action Scheduler's bundled parser refuses an expression; the default probe calls `CronExpression::factory()` of the loaded package, and there is none when the package is not loaded at compile time.
24. A declaration of kind `RecurrenceKind::Cron` becomes an Action Scheduler cron action (`as_schedule_cron_action()`, `functions.php:209`). `plan()` throws `WordPressConfigurationException`, naming the command class, the field and the reason, for: an expression of six fields; a hashed form (`#daily`), `@every` and any macro outside the six Action Scheduler knows; any other expression its parser refuses; a `timezone` other than `null` and `UTC` (Action Scheduler evaluates cron in UTC, and WordPress sets the default time zone to UTC, `wp-settings.php:73`); a `jitter`.
25. A declaration of kind `RecurrenceKind::Frequency`:
    - with a fixed `frequencySeconds()` of 60 or more becomes a WP-Cron event (`wp_schedule_event()`, `wp-includes/cron.php:234`) on an interval registered through `cron_schedules` (`:1139`) under `<component>_every_<seconds>s`;
    - with a calendar frequency (`frequencySeconds() === null`) takes the Action Scheduler path, as FW-008 fixes: one pending single action at a time, `ActionSchedulerChain`. The tick schedules the next action at the next run date of Symfony's `PeriodicalTrigger` for the declaration's `every`, before it dispatches;
    - under 60 seconds, or with a `jitter`, is refused: WP-Cron runs at most once a minute and neither host has jitter.
26. **Each declaration is one hook.** `#[RecurringCommand]` is repeatable (FW-008). The hook is `<component>_recurring_<first 8 hex of sha1(commandClass|kind|expression or interval|json of arguments)>` and the `fingerprint` is the full `sha1` of the same values, so the same class with two schedules or two argument sets is two hooks. `plan()` throws only when two declarations are identical. A declaration with `transports` is refused: routing is `#[AsMessage]`, and a redispatch list has no place in a host action. A declaration whose attribute sets `from` or `until` is refused: the framework's declaration does not expose them yet (WP-011, requirements), and a projection that ignored them would drop part of the declaration.
27. **The compile checks it first.** `WpMessengerPass` runs after the framework's `RecurringCommandPass` and plans the declarations of the catalog it registered, with the default probe, so an expression WordPress cannot express fails the cold build, before any install. The catalog carries `transports`, `from` and `until`. The plan is compiled into the definition of `WpRecurringScheduler`, as scalars, so no request recomputes it; without a declaration the hooks get no scheduler.
28. `Middag\WordPress\Bus\WpRecurringScheduler` (`final class`, `@api`), attached by `WpMessengerHooks::register()`:

    ```php
    public function __construct(string $component, array $plan, Closure $catalog, Closure $bus, ?LoggerInterface $logger = null);   // service closures of the catalog and of messenger.bus.default
    public function plan(): array;                    // list<WpScheduledCommand>
    public function register(): void;                 // cron_schedules filter, one tick callback per hook, the reconcile hooks
    public function intervals(mixed $schedules): array;   // the cron_schedules filter
    public function tick(mixed $fingerprint = null): void;
    public function reconcile(): void;
    public static function clear(string $component): void;   // unschedules every recorded hook and the reconcile event and deletes the state option; needs no container
    public static function isRecurringHook(string $component, string $hook): bool;
    ```

    The tick receives the fingerprint, calls `createCommand()` of its declaration and dispatches it on `messenger.bus.default` (FW-008), so routing decides inline or queued. It catches every `Throwable`, logs it once at `error` with the exception object (a `HandlerFailedException` with one nested exception is unwrapped first), and never rethrows. It is a system callback: it sets the current user to 0 before `createCommand()` and restores the user of the request in a `finally`, because Action Scheduler's async-request runner posts to `admin-ajax.php` with the cookies of the admin who loaded the page and `ALTERNATE_WP_CRON` runs in the visitor's own request, so an inline handler would otherwise run as that user.
29. **Reconcile.** On the hourly WP-Cron event `<component>_recurring_reconcile`, which `register()` schedules when it is missing, and on `action_scheduler_before_process_queue` in the Action Scheduler runner, never on a front, admin or REST request (all three are user callbacks of WP-008's table, and `init` is one), the scheduler compares the plan with the state option `<component>_recurring_state` (`['fingerprint' => <sha1 of every fingerprint>, 'hooks' => list<string>]`, autoloaded) and with what is scheduled: `as_has_scheduled_action($hook)` for an Action Scheduler hook and `wp_next_scheduled($hook)` for a WP-Cron hook. When either differs (a changed plan, a recurring action that Action Scheduler stopped after repeated failures, `ActionScheduler_Abstract_QueueRunner.php:162-173`, an event a site owner deleted) it writes the plan (a schedule Action Scheduler refuses is logged at `error` and tried again by the next reconcile): for every recorded hook not in the plan, its actions in the component's group cancelled whatever their arguments and `wp_unschedule_hook($hook)`; for every planned hook, its old schedule cleared the same way, then `as_schedule_cron_action()`, `as_schedule_single_action()` (chain) or `wp_schedule_event()` with `[$fingerprint]`; then it stores the state. `clear()`, called by `Kernel::deactivate()`, unschedules every recorded hook and the reconcile event and deletes the option, so a reactivated plugin writes the plan again. `Kernel::activate()` deletes the option too, which is how activation forces the next reconcile (WP-011).

### Requirements and guards

30. `Middag\WordPress\Bus\ActionSchedulerRequirement` (`final class`, `@api`):

    ```php
    public static function isLoaded(): bool;                 // function_exists('as_enqueue_async_action') and class_exists('ActionScheduler', false)
    public static function assert(string $neededBy): void;   // throws WordPressConfigurationException
    ```

    `WpMessengerHooks::register()` calls `assert()` at boot, before it adds any hook, when the plan holds a cron or a calendar-frequency declaration (`WpScheduleTarget::needsActionScheduler()`; `WpMessengerPass` passes the first such command class). The exception names the command class and the package `woocommerce/action-scheduler`, and the boot fails (WP-011). A transport alone does not require the package: without it the transport takes the WP-Cron fallback. The consumer that needs it requires `woocommerce/action-scheduler` and includes `action-scheduler.php` from its main file before `plugins_loaded` priority 0. The library suggests the package and does not require it.
31. `WpMessengerPass` also throws when the container holds a `scheduler.task` tag (`#[AsCronTask]`, `#[AsPeriodicTask]`): no process consumes `scheduler_<name>` on WordPress (FW-008). The exception names the tagged service ids.
32. The adapter's own jobs API does not exist. `JobSchedulerInterface`, `JobScheduler`, `ActionSchedulerDriver` and `WpCronDriver` are not part of the package, with no alias. `Middag\WordPress\Support\ActionSchedulerSupport` (`final class`, `@internal`, static) is the one wrapper over the `as_*` functions and the store; it returns a value or throws, never a silent false.
33. `CronRegistrar`, `CronInterval` and `CronScheduleDefinition` stay as the native way to attach a callback to a WordPress hook on a WP-Cron interval: "schedules a hook, never a command". `CronRegistrar::__construct(HostComponentContextInterface $context, TranslatorInterface $translator, LoggerInterface $logger)` wraps each callback in a guard, when the event is added, that logs a `Throwable` once at `error` with the exception object and the hook and never rethrows. `CronHandler` is not part of the package.
34. Each plugin has its own hook, group, state option, interval keys, container, task, transport and redelivery listeners. Two plugins in one request, and Action Scheduler shared between them, never run each other's actions.

## Symfony reference

Versions: `symfony/messenger` 7.4.24 and 8.1.12; `symfony/scheduler` 7.4.24 and 8.1.12; `symfony/dependency-injection` 7.4.25 and 8.1.13. Paths are relative to the package. Where the two lines differ the last column says how.

| Behaviour used | Package path | 7.4 | 8.1 | Difference |
|---|---|---|---|---|
| `SenderInterface::send()` | messenger `Transport/Sender/SenderInterface.php` | :32 | :32 | none |
| `ReceiverInterface::get()`, `ack()`, `reject()` | messenger `Transport/Receiver/ReceiverInterface.php` | :46, :53, :60 | :48, :55, :62 | 8.1 documents an optional `$fetchSize` |
| `TransportInterface` is sender plus receiver | messenger `Transport/TransportInterface.php` | :20 | :20 | none |
| `ListableReceiverInterface::all()`, `find()` | messenger `Transport/Receiver/ListableReceiverInterface.php` | :23, :32, :39 | :23, :32, :39 | none |
| `TransportFactoryInterface::createTransport()`, `supports()` | messenger `Transport/TransportFactoryInterface.php` | :23, :28, :30 | :23, :28, :30 | none |
| The factory strips `transport_name` from the options | doctrine-messenger `Transport/DoctrineTransportFactory.php` | :39 | :41-42 | none |
| `DelayStamp` read with `last()`; id stamp returned from `send()` | doctrine-messenger `Transport/DoctrineSender.php` | :41-43, :51 | :41-43, :51 | none |
| Routing by `TransportNamesStamp` | messenger `Transport/Sender/SendersLocator.php` | :38-42 | :38-42 | none |
| `Worker::run()`, `Worker::stop()`, idle event and stop check | messenger `Worker.php` | :85, :399, :153-155 | :97, :419, :183-185 | line shift only |
| Failure event dispatched; a throwing listener leaves the Worker before ack or reject; ack on retry, reject otherwise | messenger `Worker.php` | :280-291 | :290-301 | line shift only |
| Retry listener resends through the transport sender | messenger `EventListener/SendFailedMessageForRetryListener.php` | :47-82 (send :75) | :47-82 (send :75) | none |
| Failure listener sends to the failure sender | messenger `EventListener/SendFailedMessageToFailureTransportListener.php` | :37-72 | :37-72 | none |
| `WorkerMessageFailedEvent`, `UnrecoverableMessageHandlingException` | messenger `Event/WorkerMessageFailedEvent.php`, `Exception/UnrecoverableMessageHandlingException.php` | :26, :19 | :26, :19 | none |
| `Envelope::withoutAll()`, `last()` | messenger `Envelope.php` | :70, :102 | :70, :102 | none |
| `RecurringMessage::cron()`, `every()`, `withJitter()` | scheduler `RecurringMessage.php` | :57, :49, :94 | :57, :49, :94 | none |
| The next run of a calendar interval | scheduler `Trigger/PeriodicalTrigger.php` (`getNextRunDate()`) | class :16 | class :16 | none |
| Failed-message commands over a failure transport | messenger `Command/FailedMessagesShowCommand.php`, `FailedMessagesRetryCommand.php`, `FailedMessagesRemoveCommand.php` | present | present | none |
| A bus's middleware list is the `<bus>.middleware` parameter that `MessengerPass` reads | messenger `DependencyInjection/MessengerPass.php` (`registerBusMiddleware()`) | :387-416 | :389-418 | none |

WordPress and Action Scheduler host references (WordPress 6.9.4, paths relative to the WordPress root; Action Scheduler 3.9.3, paths relative to the package):

| Fact | Reference |
|---|---|
| Plugins are included, then `plugins_loaded` fires | `wp-settings.php:545`, `:593` |
| `plugins_loaded` priority 0 registers a bundled Action Scheduler, priority 1 initialises the latest | `action-scheduler.php:33-38` |
| The `as_*` functions return 0 until the data store is initialised; the store initialises on `init` priority 1 | `functions.php:19-23`; `classes/abstracts/ActionScheduler.php:199-236`, `:270-281` |
| `as_enqueue_async_action()`, `as_schedule_single_action()`, `as_schedule_cron_action()` | `functions.php:19`, `:69`, `:209` |
| `as_unschedule_all_actions()` cancels by hook, or by group when the hook is empty | `functions.php:312-330` |
| Arguments are JSON, stored in `extended_args varchar(8000)`; `hook varchar(191)`; a longer value throws | `classes/data-stores/ActionScheduler_DBStore.php:110-115`; `classes/schema/ActionScheduler_StoreSchema.php:63`, `:75`; `classes/abstracts/ActionScheduler_Store.php:374-378` |
| An action runs as `do_action_ref_array( $hook, array_values( $args ) )`; no callback throws | `classes/actions/ActionScheduler_Action.php:73-87` |
| A throwing action is marked failed and fires `action_scheduler_failed_execution`; a pending status is checked first | `classes/abstracts/ActionScheduler_Abstract_QueueRunner.php:93-97`, `:106-116`, `:133-143` |
| A recurring action that keeps failing stops being rescheduled | `classes/abstracts/ActionScheduler_Abstract_QueueRunner.php:162-173` |
| A running action past the failure period is marked failed and fires `action_scheduler_failed_action` | `classes/ActionScheduler_QueueCleaner.php:207-228` |
| A fatal error marks the running action failed and fires `action_scheduler_unexpected_shutdown` | `classes/ActionScheduler_FatalErrorMonitor.php:84-95` |
| `action_scheduler_before_process_queue` fires before each batch | `classes/ActionScheduler_QueueRunner.php:151` |
| `as_has_scheduled_action()`, `as_get_scheduled_actions()` | `functions.php:399`, `:442` |
| `wp-cron.php` walks a copy of the due events, and unschedules a single event before it runs the hook | `wp-cron.php:122-191`, `:156`, `:191` |
| `wp_unschedule_event()`; `_get_cron_array()` | `wp-includes/cron.php:462`; `:1231` |
| The queue runner is the WP-Cron hook `action_scheduler_run_queue`, every minute | `classes/ActionScheduler_QueueRunner.php:7-9`, `:247` |
| A cron action is built with a UTC start date and the bundled `CronExpression::factory()` | `classes/ActionScheduler_ActionFactory.php:193-202`; `functions.php:489-497`; `lib/cron-expression/CronExpression.php:60-65` |
| `wp_schedule_single_event()` drops a duplicate within ten minutes | `wp-includes/cron.php:117-140` |
| `wp_schedule_event()`, `wp_clear_scheduled_hook()`, `wp_next_scheduled()` | `wp-includes/cron.php:234`, `:549`, `:832` |
| `cron_schedules` filter in `wp_get_schedules()` | `wp-includes/cron.php:1103`, `:1139` |
| `WP_CRON_LOCK_TIMEOUT` is 60 seconds; `DISABLE_WP_CRON` | `wp-includes/default-constants.php:398-399`; `wp-includes/cron.php:894`, `:1021` |
| The default time zone is UTC | `wp-settings.php:73` |
| `dbDelta()`, `get_charset_collate()`, `$wpdb->prefix`, `insert()`, `delete()` | `wp-admin/includes/upgrade.php:2907`; `wp-includes/class-wpdb.php:4041`, `:245`, `:2508`, `:2769` |
| `wp_set_current_user()`, `get_userdata()` | `wp-includes/pluggable.php:27`, `:83` |
| `wp_json_encode()` | `wp-includes/functions.php:4385` |
| `register_activation_hook()`, `register_deactivation_hook()`, `register_uninstall_hook()` | `wp-includes/plugin.php:879`, `:902`, `:933` |

## Deliberate exceptions

| Exception | Reason |
|---|---|
| A host transport whose `get()` yields nothing | The host pushes each action to a hook; polling its store from a `Worker` would be a second consumer next to its own runner. The Worker of a delivery receives `WpActionReceiver` under the same transport name. |
| Redelivery by the adapter, with a delay that doubles from 60 seconds to 24 hours | Action Scheduler never retries a failed action and WP-Cron removes an event before it runs, so FW-008's "the original stays unacknowledged and is redelivered" has no host mechanism. The delay spaces the redelivery of a plumbing failure, a fatal error or a failed boot only; handler retry stays Symfony's `MultiplierRetryStrategy`. |
| Delivery is at least once | A run past the failure period is redelivered while it may still run, so a slow handler can run twice. |
| The claim of a failure-table row lasts `CLAIM_SECONDS` (300 seconds) and is not renewed while the retried handler runs | Symfony's Worker runs one handler synchronously and dispatches no event during it, so there is no point at which to renew. A retried handler that runs longer can be claimed and run again by a second retry. |
| A retry from the failure table that fails again with an unrecoverable exception deletes the message | Symfony 7.4's `SendFailedMessageToFailureTransportListener` does not send a message that failed while received from the failure transport back to it, and the Worker then rejects the claimed row. The message is logged by the listener and gone. |
| A retry from the failure table that fails again with a recoverable exception can run again at once | Symfony's retry listener sends it back to the failure transport with a `DelayStamp`, which the table does not honour, so an interactive retry of every message picks it up again in the same run, up to the strategy's `max_retries`. |
| The WP-Cron fallback has a residual loss window: a process that dies after `wp-cron.php` removed the event (`wp-cron.php:156`) and before `WpCronLease` scheduled the next lease loses the message when no earlier lease is pending. | WP-Cron removes an event before it runs the hook, and no code of the plugin runs in between. The lease of `send()` and of each attempt keeps the window to a run whose earlier lease was already consumed. |
| The WP-Cron fallback carries a random id in every argument, a lease event per message, and parks its events on deactivation | WP-Cron merges equal events within ten minutes and removes an event before it runs. The id keeps two equal messages apart; the lease is the redelivery when the run dies. |
| `serialize()` and PHP object arguments are not used, though Action Scheduler can store them | The arguments are JSON written by `CommandSerializer`; a queue row must not choose a class (FW-008). |
| A frequency of 60 seconds or more goes to WP-Cron, not to `as_schedule_recurring_action()` | A fixed interval needs no Action Scheduler, so a product with only fixed frequencies and the WP-Cron fallback does not need the package. |
| A frequency under 60 seconds, a jitter, a six-field or hashed cron, a time zone other than UTC, `transports`, `from` and `until` are refused at compile | None of them has a WP-Cron or Action Scheduler form, or the declaration does not expose them yet. FW-008 forbids dropping a declaration and failing at the first run. |
| The recurring tick never rethrows | WP-Cron has no failed state and an uncaught exception ends the cron request; a recurring Action Scheduler action that keeps failing stops being rescheduled (`QueueRunner.php:162-173`). The tick logs once with the exception object (WP-009), and reconcile reschedules a stopped action. |
| The user of a message is set by a bus middleware | WordPress does not switch the user for a queued run; the middleware sets and restores it inside the Worker, so a refused stamp goes through the official failure listener. |
| `JobScheduler`, its interface, both drivers and `CronHandler` have no alias | A jobs API next to the bus is a second path with its own semantics for the same work. |

## Tests that prove it

All tests live under `tests/` of `middag-io/wordpress`. The kit classes are the ones FW-008 and FW-024 ship.

| Clause | Test | State |
|---|---|---|
| Rule 1: the factory supports its DSN, requires a valid `transport_name`, refuses another host and any option, and is tagged by autoconfiguration | `tests/Bus/WpActionSchedulerTransportFactoryTest::supportsItsDsn`, `::requiresTheTransportName`, `::refusesOptionsAndHosts`, `::isTaggedAsATransportFactory` | coded |
| Rules 2 and 3, Action Scheduler path: refused before `init`, for a non-command, for a bad user id and above 8000 characters; async without a delay, single action with a delay rounded up; a 0 return or a throw becomes `WpTransportException`; the id stamp is returned | `tests/Bus/WpActionSchedulerTransportTest::refusesBeforeInit`, `::refusesANonCommand`, `::refusesABadUserId`, `::refusesOversizedArguments`, `tests/Integration/Bus/WpActionSchedulerTransportIntegrationTest::enqueuesAsyncWithoutDelay`, `::schedulesSingleWithDelayRoundedUp`, `::zeroReturnThrows`, `::returnsTheIdStamp` | coded |
| Rule 3, WP-Cron fallback: without Action Scheduler a single event is scheduled with its lease; two equal messages within ten minutes stay two events | `tests/Bus/WpActionSchedulerTransportTest::fallsBackToASingleWpCronEvent`, `::twoEqualMessagesAreNotMerged` | coded |
| Rule 2: `get()` is empty and `ack()` and `reject()` do nothing | `tests/Bus/WpActionSchedulerTransportTest::receiveSideIsInert` | coded |
| Rule 5: no `serialize()` or `unserialize()` in `src/`, and no retry strategy, attempt counter or own stamp in `src/Bus` | `tests/Architecture/NoOwnRetryOrSerializeTest::busUsesNeitherSerializeNorAHandlerRetry` | coded |
| Rule 6: the hooks class attaches the task, the three redelivery hooks and `reconcile()`, and builds none of them before a hook fires | `tests/Bus/WpMessengerHooksTest::buildsNothingBeforeAHookFires`, `::hookNameIsComponentPrefixed`, `tests/Integration/Bus/WpMessengerHooksIntegrationTest::attachesTheTaskAndTheRedeliveryHooks` | coded |
| Rule 7: the task reads no request input and no current user | `tests/Bus/WpMessengerTaskTest::ignoresPoisonedSuperglobals`, `tests/Architecture/NoSuperglobalsInBusTest::busReadsNoSuperglobal` | coded |
| Rule 8: a malformed argument and an undecodable row are logged and complete; handled, recoverable, unrecoverable and spent outcomes | `tests/Bus/WpMessengerTaskTest::malformedArgumentIsLoggedAndCompletes`, `::undecodableRowIsLoggedAndCompletes`, `::handledAcks`, `::recoverableIsResentWithDelayAndRedelivery`, `::unrecoverableGoesToTheFailureTransport`, `::spentRetriesGoToTheFailureTransport` | coded |
| Rules 6 and 8, WP-Cron lease: scheduled with the message by `send()`, renewed before the task is built, removed when the task returns, left when the run dies, rethrows or never starts; an id runs once per process; a failed boot reschedules only without a pending lease | `tests/Integration/Bus/WpCronLeaseTest::theLeaseIsRenewedBeforeTheTaskIsBuilt`, `::theLeaseIsRemovedOnReturn`, `::theLeaseStaysWhenTheRunDies`, `::aLateCronRunsTheMessageOnce`, `::aLeaseRunThatDiesKeepsTheMessage`, `::aFailedBootWithAPendingLeaseSchedulesNoCopy`, `::aWpCronMessageAfterActionSchedulerLoadsRunsOnce`, `::aLeaseSchedulingErrorRunsNoTaskAndLogsCritical`, `tests/Integration/Bus/WpRedeliveryTest::aFailedBootKeepsTheWpCronMessage`, `::aDeactivatedPluginKeepsItsPendingWpCronMessages`, `::aFatalBeforeTheLeaseKeepsTheMessage` | coded |
| Rule 9: the receiver yields only due rows, leaves the queue on ack and reject, drops and logs an undecodable row | `tests/Bus/WpHostReceiverConformanceTest` (extends `HostReceiverConformanceTestCase`) | coded |
| Rule 10: a failing retry or failure send rethrows after a `critical` line; a failed boot rethrows with one `critical` line per process; any other failure never rethrows | `tests/Bus/WpHostTaskFailureSemanticsTest` (extends `HostTaskFailureSemanticsConformanceTestCase`), `::aFailedSendIsLoggedCritical`, `tests/Bus/WpMessengerTaskTest::handlerFailureNeverRethrows` | coded |
| Rule 11: the middleware sits between `failed_message_processing_middleware` and `send_message` through the bus middleware parameter; an invalid user (a string, a UUID, 0) or an unknown one goes to the failure transport through the official listener, stamp unchanged, and no handler runs; the stamped user is set and restored; no code dispatches `WorkerMessageFailedEvent`; the transport keeps the type of the id and refuses a bad one | `tests/Bus/WpUserContextMiddlewareTest::isInsertedBetweenFailedMessageProcessingAndSendMessage`, `::anInvalidUserIsUnrecoverable`, `::anUnknownUserIsUnrecoverable`, `::runsAsTheStampedUserAndRestores`, `::aMessageWithoutAUserRunsWithNoUser`, `tests/Bus/WpActionSchedulerTransportTest::keepsTheUserIdAndItsType`, `tests/Architecture/NoManualFailureEventTest::noCodeDispatchesWorkerMessageFailedEvent` | coded |
| Rule 12: a failed execution, a fatal error and a timeout of the component hook are redelivered once with the same body and headers, a doubled delay capped at 86400 and an incremented count; the failed action is deleted; two runners that see the same failed id make one copy; a claim left by a dead runner is redelivered by a reconcile after the failure period; another hook or group is ignored | `tests/Integration/Bus/WpRedeliveryTest::redeliversAFailedExecution`, `::redeliversAFatalError`, `::redeliversATimedOutAction`, `::deletesTheFailedActionOnce`, `::twoRunnersRedeliverOneFailedActionOnce`, `::aClaimLeftByADeadRunnerIsRedeliveredByTheNextReconcile`, `::ignoresOtherHooks`, `::delayDoublesAndCaps` | coded |
| Rule 12: `reconcile()` redelivers what failed while the product was inactive or failed to boot, and a reactivated plugin loses no message; a 0 schedule is logged and retried | `tests/Integration/Bus/WpRedeliveryTest::reconcileRedeliversAfterAFailedBoot`, `::reconcileRedeliversAfterReactivation`, `::aZeroScheduleIsLoggedAndRetried` | coded |
| Rules 13 and 14: the copy keeps the `handled` stamp; a run past the failure period is redelivered | `tests/Integration/Bus/WpRedeliveryTest::keepsTheHandledStamp`, `::atLeastOnceAfterTheFailurePeriod` | coded |
| Rules 15 to 17: the failure factory validates the table; the transport inserts, lists, finds, acks and rejects, skips an undecodable row, resolves the prefix at call time; one runner claims a row and an expired claim is taken again; a retry that fails unrecoverably again deletes the message; `createSql()` is `dbDelta`-formatted and creates the table on a real database | `tests/Bus/WpFailureTransportFactoryTest::validatesTheTable`, `::createSqlIsDbDeltaFormatted`, `tests/Integration/Bus/WpFailureTransportTest::sendInsertsARow`, `::allAndFind`, `::skipsAnUndecodableRowAndLogs`, `::resolvesThePrefixAtCallTime`, `::missingTableThrows`, `::aClaimedRowIsNotRunByASecondRunner`, `::anExpiredClaimIsTakenAgainAndTheOldOwnerDeletesNothing`, `::dbDeltaCreatesTheTable`, `tests/Integration/Bus/FailedMessagesConsoleTest::aRetryThatFailsUnrecoverablyAgainDeletesTheMessage` | coded |
| Rule 18: `configure()` registers only the factories and the pass; the compile fails without a `wp-failure://` failure transport, for an in-memory one and for a table other than the product's | `tests/Runtime/WpBootstrapMessengerTest::configureRegistersOnlyFactoriesAndPass`, `tests/Bus/DependencyInjection/WpMessengerPassTest::failsWithoutAFailureTransport`, `::failsForAnInMemoryFailureTransport`, `::failsForAnotherTable`, `::passesWithTheProductsTable` | coded |
| Rules 19 and 20: show, retry and remove are Symfony's commands; a retry handles the message through a Worker as its user and deletes the row; a row another runner holds is never retried twice; the WP-CLI command registers only under WP-CLI | `tests/Integration/Bus/FailedMessagesConsoleTest::showListsTheFailedMessage`, `::retryHandlesTheMessageAsItsUserAndDeletesTheRow`, `::removeDeletesTheRow`, `::twoRunnersNeverRunAFailedMessageTwice`, `tests/Bus/FailedMessagesCommandRegistrarTest::registersUnderWpCliOnly` | coded |
| Rule 17: the failure table is `<table prefix>messenger_failures`; a WordPress table name is refused by the table, the transport factory and the uninstall, which drops nothing then; a prefix that cannot carry the name is refused | `tests/Bus/WpFailureTableTest::theNameDerivesFromTheTablePrefix`, `::aCoreTableNameIsRefused`, `::aPrefixTheNameCannotCarryIsRefused`, `::uninstallCanNeverDropACoreTable`, `tests/Integration/Bus/WpMessengerUninstallerTest::uninstallNeverDropsAWordPressTable`, `tests/Runtime/WpProductOptionsTest::theFailureTableDerivesFromTheTablePrefix` | coded |
| Rules 21 and 22: uninstall cleans the product's own actions, events, options and table with no container, and leaves another product's, another group's and a look-alike component's; the boot report names a missing table | `tests/Integration/Bus/WpMessengerUninstallerTest::uninstallCleansEverything`, `tests/Integration/Bus/WpFailureTransportTest::reportsAMissingTable` | coded |
| Rules 23 to 26: the plan for a cron, a fixed frequency and a calendar frequency; each refusal names the command and the field; one class with two schedules or two argument sets gives two hooks; `transports`, `from` and `until` are refused | `tests/Bus/WpRecurringProjectionTest::cronBecomesAnActionSchedulerCron`, `::frequencyBecomesAWpCronInterval`, `::aCalendarFrequencyBecomesAnActionSchedulerChain`, `::refusesSixFieldsHashedAndUnknownMacros`, `::refusesAForeignTimezone`, `::refusesJitter`, `::refusesUnderSixtySeconds`, `::aRepeatedAttributeGivesTwoHooks`, `::argumentsAreInTheHook`, `::refusesTransportsFromAndUntil` | coded |
| Rule 27: the compile fails for a declaration WordPress cannot express, and the plan is compiled into the scheduler | `tests/Bus/DependencyInjection/WpMessengerPassTest::anInexpressibleDeclarationFailsTheCompile`, `::thePlanIsCompiled` | coded |
| Rule 28: the tick dispatches `createCommand()`, logs a failure once with the exception object, never rethrows; a chain tick schedules the next run first; the command is dispatched with user 0 whoever is logged in, and the user is restored | `tests/Bus/WpRecurringSchedulerTest::tickDispatchesTheCommand`, `::tickLogsAndNeverRethrows`, `tests/Integration/Bus/WpRecurringSchedulerIntegrationTest::aChainTickSchedulesTheNextRunFirst`, `::aTickRunsWithNoUserWhoeverLoadedTheRunnerRequest` | coded |
| Rule 29: reconcile writes the plan when the state or the schedule differs, reschedules a vanished action, removes stale hooks; `clear()` deletes the option; activation forces the next reconcile; no reconcile on a front request | `tests/Integration/Bus/WpRecurringSchedulerIntegrationTest::reconcileWritesThePlan`, `::aVanishedActionIsRescheduled`, `::reconcileRemovesStaleHooks`, `::reconcileSkipsWhenUnchanged`, `::clearDeletesTheStateOption`, `::reactivationWritesThePlanAgain`, `tests/Bus/WpRecurringSchedulerTest::reconcileNeverRunsOnAFrontRequest` | coded |
| Rule 30: `assert()` names the need and the package; a cron or calendar declaration without the package fails the boot before any hook; a transport alone takes the fallback | `tests/Bus/ActionSchedulerRequirementTest::assertNamesTheNeedAndThePackage`, `tests/Bus/WpMessengerHooksTest::bootFailsForACronDeclarationWithoutThePackage`, `::aTransportAloneUsesTheFallback` | coded |
| Rule 31: a `scheduler.task` tag fails the compile | `tests/Bus/DependencyInjection/WpMessengerPassTest::schedulerTaskTagFails` | coded |
| Rules 32 and 33: the job-API types and `CronHandler` do not exist; `as_*` functions only through the support class; the cron guard logs and never rethrows | `tests/Architecture/NoShadowJobsApiTest::noJobSchedulerTypesExist`, `::asFunctionsAreCalledOnlyThroughTheSupportClass`, `tests/Cron/CronRegistrarGuardTest::exceptionIsLoggedOnceWithTheObject`, `tests/Cron/CronRegistrarTest::registerAddsActionForEachEvent` | coded |
| Rule 34: two plugins in one request run only their own actions | `tests/Runtime/TwoPluginsOneRequestTest::eachPluginRunsOnlyItsOwnActions` (WP-011) | coded |
| The transports, the task and the redelivery run end to end against a real Action Scheduler and against WP-Cron, through a product's compiled container | `tests/Integration/Bus/WpMessengerIntegrationTest::sendRunRetryAndFail`, `::aFatalErrorIsRedelivered`, `::theWpCronFallbackDelivers` | coded |

The integration suite runs with Action Scheduler 3.9.3 installed by `bin/wp-integration-setup.sh` (pinned by SHA-256) and loaded by a must-use loader before `plugins_loaded`, as a product loads it from its main file.

## Consumer impact

**WordPress products**
- Declare the transports in `MessengerOptions` (WP-011 shows it), the failure transport with the table of `WpProductOptions::$failureTable`, which `failureTable: true` derives as `<table prefix>messenger_failures`. A product with no async routing declares neither and needs no table.
- Require `woocommerce/action-scheduler` and include `action-scheduler.php` from the main file when the product declares a cron expression or a calendar frequency, or wants Action Scheduler's queue; without it, queued messages use WP-Cron single events.
- Declare recurring work with `#[RecurringCommand]`: five-field cron or one of the six macros in UTC, a calendar frequency (both on Action Scheduler), or a fixed frequency of 60 seconds or more (WP-Cron). Anything else fails the compile.
- Set `action_scheduler_failure_period` above the longest handler, keep handlers idempotent, and run WP-Cron or the queue from a system cron when `DISABLE_WP_CRON` is set.
- Replace `JobScheduler`, `JobSchedulerInterface`, the drivers and `CronHandler::dispatch()` with a dispatch on the bus and a closure over an injected service; none has an alias.
- Pass a `LoggerInterface` as the third argument of `CronRegistrar`.
- Name the failure table after the product's table prefix and raise the schema version when the table is added: the schema step creates it.
- Expect a stamped user to be an integer: a string id reaches the failure transport unhandled.
- Use `<root> failed show|retry|remove`, or `FailedMessagesConsole` behind an admin page whose callback calls `WpCallbackGate::enforce()` on its own domain action.

**WordPress boilerplate**
- Ships a handler, a routed message, a `#[RecurringCommand]` with a cron expression and one with a frequency, the failure table in its schema step, and the test that compares `RecurringCommandCatalog::all()` with `WpRecurringProjection::plan()`.
- Documents the Action Scheduler include and the WP-Cron fallback. Ships no jobs API, no command worker and no schedule runner.

**Demo, WordPress shell**
- The shared `domain/` declares handlers, routing and schedules with attributes only, so the same domain runs on every shell.
- The WordPress shell runs the queue and one scheduled command in its end-to-end suite, kills a run with a fatal error and sees it redelivered, drives a failing message to `WpFailureTransport` and retries it through the WP-CLI command.
