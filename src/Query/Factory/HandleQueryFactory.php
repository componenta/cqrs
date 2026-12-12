<?php

declare(strict_types=1);

namespace Componenta\CQRS\Query\Factory;

use Componenta\Config\ContainerValue;
use Componenta\CQRS\Query\HandleQuery;
use Componenta\CQRS\Query\Locator\QueryHandlerLocatorInterface;
use Componenta\DI\CallableInvoker;
use Componenta\DI\CallableInvokerInterface;

final class HandleQueryFactory
{
    public function __invoke(ContainerValue $container): HandleQuery
    {
        return new HandleQuery(
            $container->service(QueryHandlerLocatorInterface::class),
            $container->findService(CallableInvokerInterface::class) ?? new CallableInvoker(),
        );
    }
}
