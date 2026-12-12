<?php

declare(strict_types=1);

namespace Componenta\CQRS\Command\Factory;

use Componenta\Config\ContainerValue;
use Componenta\CQRS\Clock\UtcClock;
use Componenta\CQRS\Command\OperationFactory;
use Componenta\Identity\UuidFactory;
use Componenta\Identity\UuidFactoryInterface;
use Psr\Clock\ClockInterface;

final class OperationFactoryFactory
{
    public function __invoke(ContainerValue $container): OperationFactory
    {
        return new OperationFactory(
            $container->findService(ClockInterface::class) ?? new UtcClock(),
            $container->findService(UuidFactoryInterface::class) ?? new UuidFactory(),
        );
    }
}
