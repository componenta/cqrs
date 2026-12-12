<?php

declare(strict_types=1);

namespace Componenta\CQRS\Command\Factory;

use Componenta\Config\ContainerValue;
use Componenta\CQRS\Clock\UtcClock;
use Componenta\CQRS\Command\Locator\CommandHandlerLocatorInterface;
use Componenta\CQRS\Command\Middleware\HandleCommandHandler;
use Componenta\DI\CallableInvokerInterface;
use Psr\Clock\ClockInterface;

final class HandleCommandHandlerFactory
{
    public function __invoke(ContainerValue $container): HandleCommandHandler
    {
        return new HandleCommandHandler(
            $container->service(CommandHandlerLocatorInterface::class),
            $container->service(CallableInvokerInterface::class),
            $container->findService(ClockInterface::class) ?? new UtcClock(),
        );
    }
}
