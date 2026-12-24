# Componenta CQRS

`componenta/cqrs` is the neutral CQRS runtime for PHP 8.5.13+ with Componenta DI 6.

```bash
composer require componenta/cqrs
```

Register `Componenta\CQRS\ConfigProvider`. It provides the standard command/query buses, locators, operation factory, metadata provider, and the shared arrays of CQRS registrations.

DI factories accept `Componenta\Config\ContainerValue` from Config 4.1. Factories use `service()` for required dependencies and `findService()` for optional ones. Locators read registration maps with `get()` because they contain arrays. The buses read their middleware lists from the configuration snapshot. Invalid service types raise `Componenta\Config\Exception\InvalidContainerValueException`. A decorator registered under `HandleCommandHandler::class` must implement `OperationHandlerInterface`.

## Commands and operations

```php
$operation = $commands->dispatch(new CreateUserCommand($email));
$result = $operation->result?->value;
```

One `dispatch()` creates one `OperationInterface` and sends it through the complete command pipeline.

An operation contains:

- UUID `id` (UUIDv7 by default);
- the `command` instance;
- `createdAt`, the timestamp when the operation was created for dispatch (UTC by default);
- `attributes` with a strict `array<string,mixed>` contract;
- optional `OperationResult`, whose `processedAt` records synchronous completion.

`$operation->isCompleted` is a read-only boolean. Every `OperationInterface` implementation must return `$operation->result !== null`. A new or deferred operation has no result. A synchronous handler that returns `void` or `null` still produces an `OperationResult`, so the returned operation is complete. `withResult()` sets the result once on a new operation. The original stays unchanged.

The terminal command handler rejects a completed operation before looking up or invoking its handler. This guard does not provide distributed idempotency. After a normal dispatch through Componenta Queue, `EnqueueMiddleware::isAsync($operation)` checks for asynchronous mode and the absence of a local result. A worker completes a separate operation.

`createdAt` is deliberately not named `startedAt`: operation creation happens before middleware and is not the same thing as handler execution start. Async transports must not restore producer `createdAt` as a worker execution timestamp.

CQRS keeps the operation factory separate from middleware composition:

```php
$bus = new Componenta\CQRS\Command\CommandBus(
    commandHandler: $terminalHandler,
    middlewares: [
        $firstMiddleware,
        $secondMiddleware,
    ],
    operationFactory: $operationFactory,
);
```

The operation factory is optional; `OperationFactory` is used by default.

### Clock and UUID configuration

The built-in operation factory depends on PSR-20 `ClockInterface` and Identity `UuidFactoryInterface`. It uses the package's `Componenta\CQRS\Clock\UtcClock` and the standard UUIDv7 generator by default. The clock is non-nullable; omit the argument to use the default rather than passing `null`.

```php
use Componenta\CQRS\Clock\UtcClock;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Command\OperationFactory;
use Componenta\Identity\UuidFactory;

$clock = new UtcClock();
$factory = new OperationFactory(clock: $clock, uuidFactory: new UuidFactory());
$operation = $factory->create($command);

// Supply already computed values directly when needed:
$operation = Operation::create(
    command: $command,
    createdAt: $clock->now(),
);
```

`Operation::create()` receives a ready `DateTimeImmutable` and optional Identity UUID; without either value it uses current UTC and UUIDv7. The operation and its immutable copies preserve the supplied objects, timezone and microseconds. Use the minimal `Componenta\Identity\UuidInterface` for operation identifiers. Ramsey UUID objects are no longer accepted by this contract.

With the CQRS config provider, registered `Psr\Clock\ClockInterface` and `Componenta\Identity\UuidFactoryInterface` services are used automatically. The handler reads the clock after a successful invocation; lifecycle events read it at construction and again only on the first successful `stop()`. A configured clock's timezone is preserved. When no clock service is registered, every stage uses `UtcClock`; an explicitly registered `null` or incorrectly typed clock is a configuration error. Clock failures propagate under the existing command and listener exception rules. No timestamp normalization or monotonic wall-clock guarantee is imposed. If a custom clock fails after a handler has run, its side effects may already have occurred.

To replace the operation factory through DI, retarget the `OperationFactoryInterface` alias in an application provider to the service ID of your custom factory. The standard concrete `OperationFactory` remains available. Do not register conflicting factory/service definitions for the same canonical DI identifier.

### Multiple commands

`BatchCommandBus` is the explicit sequential multi-dispatch decorator:

```php
$batch = new Componenta\CQRS\Command\BatchCommandBus($commands);

$operations = $batch->dispatchMany([
    new FirstCommand(),
    new SecondCommand(),
]);
```

Each command runs independently through the wrapped bus and receives its own operation. Before the first dispatch, the batch checks the selected attributes and copies their top-level values. Changing a caller reference in one handler cannot change those values for later commands. Nested objects remain shared. A missing class entry defaults to `[]`. An explicit `null` or any other non-array value fails validation. Commands run sequentially without an enclosing transaction. Nested `dispatch()` calls run immediately. Use an event, outbox, or workflow for work that must follow the current command or transaction.

## Command middleware

Command middleware implements:

```php
public function execute(
    OperationInterface $operation,
    OperationHandlerInterface $handler,
): OperationInterface;
```

`HandleCommandHandler` is the terminal handler. `ConfigProvider` registers `EventMiddleware` as a service, but does not insert it into the pipeline automatically. Add it to `ConfigKey::COMMAND_MIDDLEWARES` when command lifecycle listeners should run.

### Middleware order

Middleware execute exactly in the order supplied by application configuration. `CommandBus` validates the middleware collection and compiles that order; it does not infer, reorder, or reject application topology based on other packages.

The order is therefore part of application behavior. For example, with retry and transaction middleware:

```text
RetryMiddleware
  TransactionMiddleware
    handler
```

creates a new transaction for each retry attempt, while:

```text
TransactionMiddleware
  RetryMiddleware
    handler
```

keeps all retry attempts inside one surrounding transaction. Neither topology is rejected by CQRS core; applications choose the semantics they need.

Optional package documentation describes useful ordering patterns and their consequences, but ordering remains configuration responsibility.

## Command lifecycle events

`EventMiddleware` can emit:

- `CommandProcessEvent` before downstream command execution;
- `CommandProcessedEvent` after success;
- `CommandFailedEvent` after failure before rethrow.

Listener failures propagate by default. The position of `EventMiddleware` relative to policy, transport, retry, lock, transaction, or custom middleware is application-defined.

**Retry and notification failures.** With `Retry → Event → handler`, a retry policy that retries an error from `CommandProcessedEvent` may execute an already successful handler again. With `Event → Retry → handler`, events describe the entire dispatch, rather than each inner attempt; failures recovered by the inner retry do not create an outer `CommandFailedEvent`. Neither arrangement provides idempotency by itself. Applications must choose retry/transaction ordering and use idempotency keys or a transactional outbox where required. See [operation-lifecycle design notes](docs/plans/cqrs-operation-lifecycle-contracts.md).

## Queries

```php
$result = $queries->handle(new GetUserQuery($id));
```

`QueryBusInterface::handle(object $query, ContextInterface|array $context = [])` normalizes array context to immutable `Context`. Query context attributes use the same non-empty string-key invariant as operation attributes. The built-in `Context` and `Operation` detach top-level PHP references from caller-owned attribute arrays; nested objects and resources are not deep-cloned.

## Registration and maps

The core package uses arrays and does not scan application classes or read cache files. It requires Config 4.1 and DI 6. Packages and applications append registration lists through their ConfigProvider:

```php
use Componenta\CQRS\ConfigKey;

final class ApplicationConfigProvider extends \Componenta\Config\ConfigProvider
{
    protected function getConfig(): array
    {
        return [
            ConfigKey::COMMAND_HANDLERS => [
                ['message' => CreateUserCommand::class, 'service' => CreateUserHandler::class, 'method' => '__invoke'],
            ],
            ConfigKey::QUERY_HANDLERS => [
                ['message' => GetUserQuery::class, 'service' => GetUserHandler::class, 'method' => 'handle'],
            ],
            ConfigKey::COMMAND_LISTENERS => [
                ['message' => CreateUserCommand::class, 'service' => AuditListener::class, 'priority' => 10,
                 'events' => [\Componenta\CQRS\Command\Event\CommandProcessedEvent::class]],
            ],
        ];
    }
}
```

Register the core provider before application providers. Handler and listener services use normal DI autowiring or explicit factories. The shared DI service `cqrs.maps` contains three arrays: `command_handlers`, `query_handlers`, and `command_listeners`. Each locator receives its own section.

For direct construction, handlers are keyed by message name:

```php
$locator = new \Componenta\CQRS\Command\Locator\CommandHandlerLocator([
    CreateUserCommand::class => ['service' => CreateUserHandler::class, 'method' => '__invoke'],
], $container);

$command = new CreateUserCommand($email);
$handler = $locator->locateFor($command);
$handler($command); // Direct call when no additional arguments are required.
```

Identical handler registrations collapse; different handlers for one name throw `CqrsMapConflictException`. Identical explicit listener registrations throw `InvalidCqrsMapException`. Listeners run by descending priority, then service ID and canonical event list. An empty event list matches every command lifecycle event.

Names are resolved for each message instance. `supports()` does not instantiate a handler. Each `locateFor()` obtains services through the container, preserving the container's sharing rules. Listeners are filtered by event before service lookup.

[componenta/cqrs-app](https://github.com/componenta/cqrs-app) adds attribute discovery and `app:build`. A current file avoids discovery; a missing or invalid file falls back to source. Both paths use these same locators and registration rules.

## Name resolution and support

Command and query name resolvers implement the corresponding name-resolver interface. Their contracts are independent of handler registration:

- `supports(message)`: true when the resolver can determine the message name; false is a normal capability-check result. It does not establish that a handler is registered.
- `resolve(message)`: returns the name used for lookup, or throws the respective `UnsupportedCommandException` / `UnsupportedQueryException` for an unsupported message. Other resolution failures propagate unchanged.

The default resolvers support every object, using its explicit `NamedCommandInterface` / `NamedQueryInterface` name if provided, otherwise its PHP class name. Composite resolvers choose the first supporting delegate in configuration order, then the supporting fallback. If none supports the message, `supports()` returns false and `resolve()` throws the corresponding unsupported-message exception. A failure in a selected resolver does not trigger fallback.

The default array locators use an injected name resolver only when it supports the message. Otherwise they use the default naming rules. A locator's own `supports()` checks whether it owns the message (whether a matching registration exists in an array locator), without constructing or executing a handler. True does not guarantee successful service resolution. A composite locator delegates to its first supporting locator or its configured fallback and propagates failure from that selection.

## Failure contracts

The command and query buses propagate failures from the relevant processing stage without wrapping them. The package-wide `Componenta\CQRS\Exception\ExceptionInterface` extends `Throwable` and marks all CQRS-owned exceptions. The bus contracts expose this interface for CQRS failures and `Throwable` for other failures, independently of the configured container and invoker. Narrower contracts declare specific CQRS exceptions when the failure is part of their semantics (for example, unsupported messages, missing handlers, invalid arguments or completed operations). Other failures, where applicable, are covered by `Throwable`. Concrete CQRS exceptions remain available for more specific handling and retain their SPL parent types. External exceptions are not made CQRS exceptions merely because they propagate through a bus. Handler lookup failures apply only if processing reaches the terminal handler:

| Situation | Exception |
| --- | --- |
| No matching command registration | `Command\Exception\HandlerNotFoundException` |
| No matching query registration | `Query\Exception\HandlerNotFoundException` |
| Mapped command service does not satisfy the callable descriptor | `Command\Exception\InvalidHandlerException` |
| Mapped query service does not satisfy the callable descriptor | `Query\Exception\InvalidHandlerException` |
| Invalid operation attributes or array query context | `Exception\InvalidArgumentException` |
| Invalid CQRS configuration | `Exception\InvalidConfigurationException` |
| Reusing a completed operation | `Command\Exception\OperationAlreadyCompletedException` |
| Mapped service missing or failing to initialize | Original external `Throwable` |
| Callable preparation or argument resolution fails | Original external `Throwable` |
| Handler or middleware throws | Original escaping throwable |

CQRS exception names in this table are relative to `Componenta\CQRS`. `HandlerNotFoundException` carries the resolved logical message name; an absent DI service for an existing registration is a container failure, not a missing-handler registration.

A middleware can return without reaching the terminal handler. A query result of null is valid, and a command operation may have no result when processing is deferred. A completed synchronous command returning null has an `OperationResult` whose value is null. Neither bus converts a failure into a null result.

`EventMiddleware` may explicitly suppress listener-body errors when configured to do so. If notifying listeners of a downstream failure also fails, `CommandFailureNotificationException` preserves both exceptions. The bus itself does not catch or translate exceptions. Malformed registrations and invalid middleware configuration are rejected during map or pipeline construction, not reported as missing handler registrations.

## Metadata

`CommandMetadataProviderInterface` exposes one operation:

```php
$attribute = $metadata->get($command, MyAttribute::class);
```

The default `ReflectionCommandMetadataProvider` reads the command class independently of handler registration and maps. Each call creates a fresh attribute, including object arguments. An absent attribute or command class returns `null`. The built-in provider uses a bounded cache of reflection descriptors for loaded classes; it never caches attribute instances or their constructor arguments. An unavailable class is checked again on subsequent lookups. Invalid attribute declarations, repeated metadata, or construction failures throw `InvalidCommandMetadataException`; construction failures retain their original cause.

Retry and lock middleware use this provider. Their attributes need no separate registration or compilation.

## Discovery attributes

`componenta/cqrs-app` discovers handlers and listeners. With `componenta/cqrs-queue` installed it also registers commands marked with `#[Componenta\CQRS\Queue\Attribute\Async('product.update')]`.

```php
#[Componenta\CQRS\Command\Attribute\AsCommandHandler]
#[Componenta\CQRS\Command\Attribute\AsCommandListener(CreateUserCommand::class)]
#[Componenta\CQRS\Query\Attribute\AsQueryHandler]
```

A handler's message must occupy the first parameter slot. CQRS supplies that argument and delegates invocation to the configured `CallableInvokerInterface`. The default `CallableInvoker` does not inject missing arguments; a DI-aware custom invoker may supply additional dependencies. Attribute discovery itself does not perform argument injection.

Terminal handlers pass the callable returned by the locator and the message to the configured invoker unchanged. Callable interpretation, visibility checks, and argument resolution belong to the invoker. In DI 6, exact string service IDs take precedence over callable syntax. When native target identity is required, a locator can provide an unambiguous callable, such as a first-class callable or a public static method array.

## Optional packages

| Package | Responsibility |
|---|---|
| `componenta/cqrs-app` | Attribute discovery and explicit map building |
| `componenta/cqrs-policy` | Command/query authorization |
| `componenta/cqrs-retry` | Retry metadata and middleware |
| `componenta/cqrs-lock` | Resource locking |
| `componenta/cqrs-transaction-cycle` | Cycle Database transactions |
| `componenta/cqrs-queue` | Publish and handle queued commands with CQRS |
| `componenta/queue` | Messages, delivery, retries and workers |
| `componenta/queue-cycle` | Persistent queues backed by Cycle Database |
| `componenta/queue-console` | Symfony Console commands for workers and failed messages |

## Verification

```bash
composer test
composer analyse
composer test:negative
composer bench
```

The [consumer checks](tests/compatibility/external-packages.php) use [pinned revisions](tests/compatibility/external-packages.json) for the application, queue, policy, retry, lock and transaction integrations. The minimum-version jobs install Componenta Lock 2.0.0, Cycle Database 2.24.1 and Queue 1.1.0 in separate workspaces. For policy tests, set `COMPONENTA_TEST_REDIS_PORT` to an isolated local Redis instance. The [negative controls](tests/compatibility/external-negative-controls.json) must cause an assertion failure and pass again after the original source is restored.

CI runs Pest and PHPStan at maximum level on PHP 8.5 and an isolated production-consumer smoke test with minimum supported dependency versions on PHP 8.6. Development CI verifies pinned DI 6 and Config 4.1 compatible Identity source snapshots; release CI installs the declared stable dependencies. The PHPBench suite separates construction, routing, attribute and metadata operations from real DI-backed dispatch. It also measures operation and result creation, UUID generation, the UTC clock, and event creation with propagation stopping. Dependency changes require isolated baseline and candidate installations with matching common dependency versions. Composer audits the full development dependency set for security advisories and enforces a strict production dependency audit.

### Current dependency integration

The [isolated dependency consumer](integration/latest-dependencies/README.md) installs Config 4.1, Reflection 3, DI 6, CQRS 5, and the HTTP support graph using their actual development branch aliases. It includes reproducible installation and production-consumer verification commands.
