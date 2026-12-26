<?php

declare(strict_types=1);

namespace Componenta\CQRS\Benchmarks;

use ArrayObject;
use Attribute;
use Componenta\CQRS\Command\CommandBus;
use Componenta\CQRS\Command\Locator\CommandHandlerLocatorInterface;
use Componenta\CQRS\Command\Metadata\CommandMetadataProviderInterface;
use Componenta\CQRS\Command\Metadata\ReflectionCommandMetadataProvider;
use Componenta\CQRS\Command\Middleware\HandleCommandHandler;
use Componenta\CQRS\Command\Middleware\MiddlewareInterface as CommandMiddlewareInterface;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Query\Context\ContextInterface;
use Componenta\CQRS\Query\HandleQuery;
use Componenta\CQRS\Query\Locator\QueryHandlerLocatorInterface;
use Componenta\CQRS\Query\Middleware\MiddlewareInterface as QueryMiddlewareInterface;
use Componenta\CQRS\Query\QueryBus;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Groups;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;
use PhpBench\Attributes\Warmup;
use RuntimeException;

#[BeforeMethods('setUp')]
#[Iterations(5)]
#[Warmup(2)]
final class CqrsBench
{
    private CommandBus $commandBusWithoutMiddleware;
    private CommandBus $commandBusWithTwoMiddlewares;
    private CommandBus $commandBusWithEightMiddlewares;
    private QueryBus $queryBusWithoutMiddleware;
    private QueryBus $queryBusWithTwoMiddlewares;
    private QueryBus $queryBusWithEightMiddlewares;
    private CommandMetadataProviderInterface $reflectionCommandMetadata;
    private BenchmarkCommand $command;
    private BenchmarkQuery $query;

    public function setUp(): void
    {
        $this->reflectionCommandMetadata = new ReflectionCommandMetadataProvider();
        $this->command = new BenchmarkCommand('payload');
        $this->query = new BenchmarkQuery('payload');

        $trace = new ArrayObject();
        $this->configureBuses($trace);
        $this->verifyBuses($trace);
        $this->configureBuses(null);
    }

    private function configureBuses(?ArrayObject $trace): void
    {
        $commandHandler = new HandleCommandHandler(new BenchmarkCommandHandlerLocator($trace));
        $queryHandler = new HandleQuery(new BenchmarkQueryHandlerLocator($trace));
        $commandMiddleware = static fn(int $index): BenchmarkCommandMiddleware => new BenchmarkCommandMiddleware($trace, $index);
        $queryMiddleware = static fn(int $index): BenchmarkQueryMiddleware => new BenchmarkQueryMiddleware($trace, $index);
        $this->commandBusWithoutMiddleware = new CommandBus($commandHandler);
        $this->commandBusWithTwoMiddlewares = new CommandBus(
            $commandHandler,
            array_map($commandMiddleware, range(0, 1)),
        );
        $this->commandBusWithEightMiddlewares = new CommandBus(
            $commandHandler,
            array_map($commandMiddleware, range(0, 7)),
        );

        $this->queryBusWithoutMiddleware = new QueryBus($queryHandler);
        $this->queryBusWithTwoMiddlewares = new QueryBus($queryHandler, ...array_map($queryMiddleware, range(0, 1)));
        $this->queryBusWithEightMiddlewares = new QueryBus($queryHandler, ...array_map($queryMiddleware, range(0, 7)));
    }

    private function verifyBuses(ArrayObject $trace): void
    {
        foreach ([
            [$this->benchCommandDispatchWithoutMiddleware(...), $this->benchQueryHandleWithoutMiddleware(...), []],
            [$this->benchCommandDispatchWithTwoMiddlewares(...), $this->benchQueryHandleWithTwoMiddlewares(...), range(0, 1)],
            [$this->benchCommandDispatchWithEightMiddlewares(...), $this->benchQueryHandleWithEightMiddlewares(...), range(0, 7)],
        ] as [$command, $query, $order]) {
            $trace->exchangeArray([]);
            $operation = $command();
            if (!$operation->isCompleted || $operation->command !== $this->command
                || $operation->result?->value !== 'payload' || $trace->getArrayCopy() !== [...$order, 'handler']
            ) {
                throw new RuntimeException('Unexpected command result or middleware order.');
            }
            $trace->exchangeArray([]);
            if ($query() !== 'payload' || $trace->getArrayCopy() !== [...$order, 'handler']) {
                throw new RuntimeException('Unexpected query result or middleware order.');
            }
        }

        $metadata = $this->benchReflectionCommandMetadataLookup();
        if (!$metadata instanceof BenchmarkMetadata || $metadata->transport !== 'bench' || $metadata->delay !== 3) {
            throw new RuntimeException('Unexpected command metadata.');
        }
    }

    #[Revs(5000)]
    #[Groups(['cqrs', 'command', 'dispatch'])]
    public function benchCommandDispatchWithoutMiddleware(): OperationInterface
    {
        return $this->commandBusWithoutMiddleware->dispatch($this->command);
    }

    #[Revs(5000)]
    #[Groups(['cqrs', 'command', 'dispatch', 'middleware'])]
    public function benchCommandDispatchWithTwoMiddlewares(): OperationInterface
    {
        return $this->commandBusWithTwoMiddlewares->dispatch($this->command);
    }

    #[Revs(5000)]
    #[Groups(['cqrs', 'command', 'dispatch', 'middleware'])]
    public function benchCommandDispatchWithEightMiddlewares(): OperationInterface
    {
        return $this->commandBusWithEightMiddlewares->dispatch($this->command);
    }

    #[Revs(10000)]
    #[Groups(['cqrs', 'query', 'dispatch'])]
    public function benchQueryHandleWithoutMiddleware(): mixed
    {
        return $this->queryBusWithoutMiddleware->handle($this->query);
    }

    #[Revs(10000)]
    #[Groups(['cqrs', 'query', 'dispatch', 'middleware'])]
    public function benchQueryHandleWithTwoMiddlewares(): mixed
    {
        return $this->queryBusWithTwoMiddlewares->handle($this->query);
    }

    #[Revs(10000)]
    #[Groups(['cqrs', 'query', 'dispatch', 'middleware'])]
    public function benchQueryHandleWithEightMiddlewares(): mixed
    {
        return $this->queryBusWithEightMiddlewares->handle($this->query);
    }

    #[Revs(10000)]
    #[Groups(['cqrs', 'command', 'metadata', 'reflection'])]
    public function benchReflectionCommandMetadataLookup(): ?object
    {
        return $this->reflectionCommandMetadata->get(
            BenchmarkAttributedCommand::class,
            BenchmarkMetadata::class,
        );
    }

}

final readonly class BenchmarkCommand
{
    public function __construct(
        public string $payload,
    ) {
    }
}

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class BenchmarkMetadata
{
    public function __construct(
        public string $transport,
        public int $delay = 0,
    ) {
    }
}

#[BenchmarkMetadata(transport: 'bench', delay: 3)]
final readonly class BenchmarkAttributedCommand
{
    public function __construct(
        public string $payload = 'payload',
    ) {
    }
}

final readonly class BenchmarkQuery
{
    public function __construct(
        public string $payload,
    ) {
    }
}

final class BenchmarkCommandHandlerLocator implements CommandHandlerLocatorInterface
{
    public function __construct(private ?ArrayObject $trace) {}

    public function locateFor(object $command): callable
    {
        return function (BenchmarkCommand $command): string {
            $this->trace?->append('handler');

            return $command->payload;
        };
    }
}

final class BenchmarkQueryHandlerLocator implements QueryHandlerLocatorInterface
{
    public function __construct(private ?ArrayObject $trace) {}

    public function locateFor(object $query): callable
    {
        return function (BenchmarkQuery $query): string {
            $this->trace?->append('handler');

            return $query->payload;
        };
    }
}

final readonly class BenchmarkCommandMiddleware implements CommandMiddlewareInterface
{
    public function __construct(private ?ArrayObject $trace, private int $index) {}

    public function execute(OperationInterface $operation, OperationHandlerInterface $handler): OperationInterface
    {
        $this->trace?->append($this->index);

        return $handler->handle($operation);
    }
}

final readonly class BenchmarkQueryMiddleware implements QueryMiddlewareInterface
{
    public function __construct(private ?ArrayObject $trace, private int $index) {}

    public function handle(object $query, ContextInterface $context, callable $next): mixed
    {
        $this->trace?->append($this->index);

        return $next($query, $context);
    }
}
