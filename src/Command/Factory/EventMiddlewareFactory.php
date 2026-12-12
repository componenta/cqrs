<?php

declare(strict_types=1);

namespace Componenta\CQRS\Command\Factory;

use Componenta\Config\ContainerValue;
use Componenta\CQRS\Clock\UtcClock;
use Componenta\CQRS\Command\Locator\CommandListenersLocatorInterface;
use Componenta\CQRS\Command\Middleware\EventMiddleware;
use Psr\Clock\ClockInterface;

final class EventMiddlewareFactory
{
    public function __invoke(ContainerValue $container): EventMiddleware
    {
        $clock = $container->findService(ClockInterface::class) ?? new UtcClock();

        return new EventMiddleware(
            $container->service(CommandListenersLocatorInterface::class),
            clock: $clock,
        );
    }
}
