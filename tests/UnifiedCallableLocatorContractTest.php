<?php

declare(strict_types=1);

use Componenta\CQRS\Command\Locator\CommandHandlerLocator;
use Componenta\CQRS\Query\Locator\QueryHandlerLocator;
use Componenta\CQRS\Tests\Fixture\FakeContainer;
use Psr\Container\ContainerInterface;

interface CqrsAbstractHandlerDispatch
{
    public static function __callStatic(string $name, array $arguments): mixed;
}

it('preserves callable handler identity and domain exceptions through the shared inspector', function (string $locatorClass, string $invalidClass): void {
    $message = new stdClass();
    $handler = new class () {
        public function handle(object $message): object
        {
            return $message;
        }
    };
    $container = new class ($handler) implements ContainerInterface {
        public function __construct(public mixed $handler) {}
        public function get(string $id): mixed
        {
            return $this->handler;
        }
        public function has(string $id): bool
        {
            return true;
        }
    };
    $locator = new $locatorClass([
        stdClass::class => ['service' => 'handler', 'method' => 'handle'],
    ], $container);
    $resolved = $locator->locateFor($message);
    expect($resolved)->toBe([$handler, 'handle'])
        ->and($resolved($message))->toBe($message);

    $container->handler = new stdClass();
    expect(fn () => $locator->locateFor($message))->toThrow($invalidClass);
})->with([
    [CommandHandlerLocator::class, \Componenta\CQRS\Command\Exception\InvalidHandlerException::class],
    [QueryHandlerLocator::class, \Componenta\CQRS\Query\Exception\InvalidHandlerException::class],
]);

it('returns the original callable service for an __invoke descriptor', function (string $locatorClass): void {
    $message = new stdClass();
    $handler = new class () {
        public function __invoke(object $message): object
        {
            return $message;
        }
    };
    $map = [stdClass::class => ['service' => 'app.handler', 'method' => '__invoke']];

    foreach ([$handler, $handler(...), [$handler, '__invoke'], 'spl_object_id'] as $service) {
        $locator = new $locatorClass($map, new FakeContainer(['app.handler' => $service]));

        expect($locator->locateFor($message))->toBe($service);
    }
})->with([CommandHandlerLocator::class, QueryHandlerLocator::class]);

it('propagates native abstract dispatch errors for a mapped method', function (string $locatorClass): void {
    $locator = new $locatorClass(
        [stdClass::class => ['service' => 'app.handler', 'method' => 'missing']],
        new FakeContainer(['app.handler' => CqrsAbstractHandlerDispatch::class]),
    );

    expect(fn () => $locator->locateFor(new stdClass()))
        ->toThrow(Error::class, 'Cannot call abstract method');
})->with([CommandHandlerLocator::class, QueryHandlerLocator::class]);

it('does not swallow application autoload failures in a handler specification', function (string $locatorClass): void {
    $message = new stdClass();
    $missing = 'Componenta\\CQRS\\Tests\\UnifiedMissingHandler';
    $failure = new RuntimeException('handler autoload failed');
    $loader = static function (string $class) use ($missing, $failure): void {
        if ($class === $missing) {
            throw $failure;
        }
    };
    $container = new class ($missing) implements ContainerInterface {
        public function __construct(private string $service) {}
        public function get(string $id): mixed
        {
            return $this->service;
        }
        public function has(string $id): bool
        {
            return true;
        }
    };
    $locator = new $locatorClass([
        stdClass::class => ['service' => 'handler', 'method' => 'handle'],
    ], $container);
    spl_autoload_register($loader);
    try {
        try {
            $locator->locateFor($message);
            test()->fail('The application autoloader should have failed.');
        } catch (RuntimeException $caught) {
            expect($caught)->toBe($failure);
        }
    } finally {
        spl_autoload_unregister($loader);
    }
})->with([CommandHandlerLocator::class, QueryHandlerLocator::class]);
