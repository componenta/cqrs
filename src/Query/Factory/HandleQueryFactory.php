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
            $container->get(QueryHandlerLocatorInterface::class),
            $container->find(CallableInvokerInterface::class) ?? new CallableInvoker(),
        );
    }
}
