<?php

declare(strict_types=1);

use Componenta\Config\Config;
use Componenta\Config\ContainerValue;
use Componenta\Config\Environment;
use Componenta\Config\Exception\InvalidContainerValueException;
use Componenta\CQRS\Command\Factory\CommandBusFactory;
use Componenta\CQRS\Command\Factory\EventMiddlewareFactory;
use Componenta\CQRS\Command\Factory\OperationFactoryFactory;
use Componenta\CQRS\Command\Factory\HandleCommandHandlerFactory;
use Componenta\CQRS\Command\Locator\CommandHandlerLocatorInterface;
use Componenta\CQRS\Command\Locator\CommandListenersLocatorInterface;
use Componenta\CQRS\Command\Event\CommandProcessEvent;
use Componenta\CQRS\Command\Event\CommandProcessedEvent;
use Componenta\CQRS\Command\Event\CommandFailedEvent;
use Componenta\CQRS\Command\Middleware\HandleCommandHandler;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Command\OperationFactoryInterface;
use Componenta\CQRS\ConfigKey;
use Componenta\Identity\UuidFactory;
use Componenta\Identity\UuidFactoryInterface;
use Componenta\Identity\UuidGenerationVersion;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Componenta\CQRS\Query\Factory\HandleQueryFactory;
use Componenta\CQRS\Query\Factory\QueryBusFactory;
use Componenta\CQRS\Query\HandleQuery;
use Componenta\CQRS\Query\Locator\QueryHandlerLocatorInterface;
use Componenta\CQRS\Tests\Fixture\FakeContainer;
use Componenta\DI\CallableInvoker;
use Componenta\DI\CallableInvokerInterface;

/**
 * @param array<string, mixed> $services
 * @param array<string, mixed> $settings
 */
function cqrsFactoryValues(array $services, array $settings = []): ContainerValue
{
    return new ContainerValue(new FakeContainer($services), new Config($settings, new Environment([])));
}

function commandHandlerForFactoryTests(): HandleCommandHandler
{
    $locator = new class () implements CommandHandlerLocatorInterface {
        public function locateFor(object $command): callable
        {
            return static fn (object $message): object => $message;
        }
    };

    return new HandleCommandHandler($locator, new CallableInvoker());
}

function queryHandlerForFactoryTests(): HandleQuery
{
    $locator = new class () implements QueryHandlerLocatorInterface {
        public function locateFor(object $query): callable
        {
            return static fn (object $message): object => $message;
        }
    };

    return new HandleQuery($locator, new CallableInvoker());
}

it('rejects a configured command middleware service with the wrong type', function (): void {
    $container = cqrsFactoryValues([
        HandleCommandHandler::class => commandHandlerForFactoryTests(),
        'invalid.middleware' => new stdClass(),
    ], [ConfigKey::COMMAND_MIDDLEWARES => ['invalid.middleware']]);

    expect(fn () => (new CommandBusFactory())($container))
        ->toThrow(InvalidContainerValueException::class, 'invalid.middleware');
});

it('accepts a decorated terminal command handler through its public interface', function (): void {
    $terminal = new class () implements OperationHandlerInterface {
        public function handle(OperationInterface $operation): OperationInterface
        {
            return $operation;
        }
    };
    $container = cqrsFactoryValues([
        HandleCommandHandler::class => $terminal,
    ]);

    $bus = (new CommandBusFactory())($container);
    $command = new stdClass();

    expect($bus->dispatch($command)->command)->toBe($command);
});

it('injects the configured operation factory into the command bus', function (): void {
    $operationFactory = new readonly class () implements OperationFactoryInterface {
        public function create(object $command, array $attributes = []): OperationInterface
        {
            return Operation::create($command, [...$attributes, 'factory' => 'container']);
        }
    };
    $container = cqrsFactoryValues([
        HandleCommandHandler::class => commandHandlerForFactoryTests(),
        OperationFactoryInterface::class => $operationFactory,
    ]);

    $operation = (new CommandBusFactory())($container)->dispatch(new stdClass());

    expect($operation->attributes)->toBe(['factory' => 'container']);
});

it('rejects an invalid configured operation factory', function (): void {
    $container = cqrsFactoryValues([
        HandleCommandHandler::class => commandHandlerForFactoryTests(),
        OperationFactoryInterface::class => new stdClass(),
    ]);

    expect(fn () => (new CommandBusFactory())($container))
        ->toThrow(InvalidContainerValueException::class, OperationFactoryInterface::class);
});

it('rejects a configured query middleware service with the wrong type', function (): void {
    $container = cqrsFactoryValues([
        HandleQuery::class => queryHandlerForFactoryTests(),
        'invalid.middleware' => new stdClass(),
    ], [ConfigKey::QUERY_MIDDLEWARES => ['invalid.middleware']]);

    expect(fn () => (new QueryBusFactory())($container))
        ->toThrow(InvalidContainerValueException::class, 'invalid.middleware');
});

it('rejects an invalid command handler locator dependency', function (): void {
    $container = cqrsFactoryValues([
        CommandHandlerLocatorInterface::class => new stdClass(),
        CallableInvokerInterface::class => new CallableInvoker(),
    ]);

    expect(fn () => (new HandleCommandHandlerFactory())($container))
        ->toThrow(InvalidContainerValueException::class, CommandHandlerLocatorInterface::class);
});

it('rejects an invalid query callable invoker dependency', function (): void {
    $locator = new class () implements QueryHandlerLocatorInterface {
        public function locateFor(object $query): callable
        {
            return static fn (): null => null;
        }
    };
    $container = cqrsFactoryValues([
        QueryHandlerLocatorInterface::class => $locator,
        CallableInvokerInterface::class => new stdClass(),
    ]);

    expect(fn () => (new HandleQueryFactory())($container))
        ->toThrow(InvalidContainerValueException::class, CallableInvokerInterface::class);
});

it('rejects invalid registered optional clock or UUID factory rather than silently falling back', function (string $id, mixed $invalid): void {
    $container = cqrsFactoryValues([$id => $invalid]);

    expect(fn () => (new OperationFactoryFactory())($container))
        ->toThrow(InvalidContainerValueException::class, $id);
})->with([
    [\Psr\Clock\ClockInterface::class, null],
    [\Psr\Clock\ClockInterface::class, new stdClass()],
    [\Componenta\Identity\UuidFactoryInterface::class, null],
    [\Componenta\Identity\UuidFactoryInterface::class, new stdClass()],
]);

it('honors the clock and UUID binding in the command bus factory standalone fallback', function (): void {
    $time = new DateTimeImmutable('2025-01-01T10:00:00.123456+09:00');
    $clock = new class ($time) implements ClockInterface {
        public function __construct(private readonly DateTimeImmutable $time) {}
        public function now(): DateTimeImmutable { return $this->time; }
    };
    $container = cqrsFactoryValues([
        HandleCommandHandler::class => commandHandlerForFactoryTests(),
        ClockInterface::class => $clock,
        UuidFactoryInterface::class => new UuidFactory(UuidGenerationVersion::V4),
    ]);

    $operation = (new CommandBusFactory())($container)->dispatch(new stdClass());

    expect($operation->createdAt)->toBe($time)
        ->and($operation->id->version)->toBe(4);
});

it('rejects invalid clock bindings in the handler and event middleware factories', function (mixed $invalid): void {
    $locator = new class implements CommandHandlerLocatorInterface {
        public function locateFor(object $command): callable { return static fn (): null => null; }
    };
    $listeners = new class implements CommandListenersLocatorInterface {
        public function locateFor(CommandProcessEvent|CommandProcessedEvent|CommandFailedEvent $event): iterable
        {
            return [];
        }
    };
    $container = cqrsFactoryValues([
        CommandHandlerLocatorInterface::class => $locator,
        CommandListenersLocatorInterface::class => $listeners,
        CallableInvokerInterface::class => new CallableInvoker(),
        ClockInterface::class => $invalid,
    ]);

    expect(fn () => (new HandleCommandHandlerFactory())($container))
        ->toThrow(InvalidContainerValueException::class, ClockInterface::class)
        ->and(fn () => (new EventMiddlewareFactory())($container))
        ->toThrow(InvalidContainerValueException::class, ClockInterface::class);
})->with([null, new stdClass()]);

it('does not replace errors from the container with UTC defaults', function (bool $failOnHas): void {
    $failure = new RuntimeException('clock service failure');
    $container = new class ($failure, $failOnHas) implements ContainerInterface {
        public function __construct(private readonly Throwable $failure, private readonly bool $failOnHas) {}
        public function has(string $id): bool
        {
            if ($id === ClockInterface::class && $this->failOnHas) {
                throw $this->failure;
            }
            return $id === ClockInterface::class;
        }
        public function get(string $id): mixed
        {
            throw $this->failure;
        }
    };

    try {
        (new OperationFactoryFactory())(new ContainerValue($container, new Config([], new Environment([]))));
        test()->fail('Expected original container failure.');
    } catch (RuntimeException $caught) {
        expect($caught)->toBe($failure);
    }
})->with([true, false]);
